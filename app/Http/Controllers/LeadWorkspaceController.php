<?php

namespace App\Http\Controllers;

use App\Services\CurrentTelnyxLeadScope;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class LeadWorkspaceController extends Controller
{
    private const CLOSED_STATUSES = [
        'converted',
        'completed',
        'ticket issued',
        'lost',
        'not interested',
        'not_interested',
        'not qualified',
        'not_qualified',
        'duplicate',
        'invalid',
        'draft',
        'archived',
        'deleted',
        'closed',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user, 401);
        abort_if($user->isFinance(), 403, 'Finance cannot view private lead communication workspace.');

        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'scope' => ['nullable', Rule::in(['needs_attention', 'active', 'all'])],
            'assignment' => ['nullable', Rule::in(['all', 'assigned', 'unassigned'])],
            'agent_id' => ['nullable', 'integer', 'exists:users,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:1000'],
        ]);

        $scope = (string) ($data['scope'] ?? 'active');
        $assignment = (string) ($data['assignment'] ?? 'all');
        $page = max(1, (int) ($data['page'] ?? 1));
        $perPage = min(1000, max(10, (int) ($data['per_page'] ?? 500)));
        $search = trim((string) ($data['search'] ?? ''));

        $query = $this->baseQuery($request, $scope, $assignment, $data['agent_id'] ?? null, $search);
        $stats = $this->stats(clone $query);
        $total = (clone $query)->count('crm_leads.id');

        $leads = $query
            ->orderByRaw($this->priorityOrderSql())
            ->orderByRaw('COALESCE(crm_leads.last_customer_message_at, crm_leads.last_message_at, crm_leads.last_handled_at, crm_leads.first_inquiry_at, crm_leads.created_at) DESC')
            ->orderByDesc('crm_leads.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get($this->selectColumns());

        return response()->json([
            'leads' => $this->decorateLeads($leads),
            'stats' => [
                ...$stats,
                ...$this->whatsappCoverage(),
            ],
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'showing' => min($total, $page * $perPage),
                'has_more' => $page * $perPage < $total,
            ],
            'filters' => [
                'scope' => $scope,
                'assignment' => $assignment,
                'agent_id' => $data['agent_id'] ?? null,
                'search' => $search,
            ],
            'view' => [
                'title' => $user->isAgent() && ! $user->isInquiryManager() ? 'My Leads' : 'Lead Workspace',
                'owner_mode' => ! ($user->isAgent() && ! $user->isInquiryManager()),
                'default_priority' => 'customer_waiting, overdue, untouched, latest activity',
                'refresh_interval_seconds' => 30,
            ],
            'providers' => [
                'twilio_enabled' => (bool) config('twilio_omnichannel.enabled', false),
                'sendgrid_enabled' => (bool) config('twilio_omnichannel.sendgrid.enabled', false),
                'sms_enabled' => (bool) config('twilio_omnichannel.enabled', false),
                'whatsapp_enabled' => (bool) config('twilio_omnichannel.enabled', false),
                'call_enabled' => (bool) config('twilio_omnichannel.enabled', false),
                'email_enabled' => (bool) config('twilio_omnichannel.sendgrid.enabled', false),
                'simulation_notice' => config('twilio_omnichannel.enabled', false)
                    ? null
                    : 'Twilio is not connected. SMS, WhatsApp and call actions must not be shown as sent.',
            ],
            'agents' => $this->canManageAllLeads($request)
                ? $this->activeAgents()
                : [],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    private function baseQuery(Request $request, string $scope, string $assignment, ?int $agentId, string $search): Builder
    {
        $user = $request->user();
        $query = DB::table('crm_leads')
            ->leftJoin('users', 'users.id', '=', 'crm_leads.assigned_agent_id');

        // CURRENT_TELNYX_WORKSPACE_SCOPE:
        // ZOYA_VERIFIED_LEAD_EXCEPTION_V2_WORKSPACE
        $query->where(function (Builder $operationalScope): void {
            CurrentTelnyxLeadScope::apply(
                $operationalScope
            );

            $operationalScope->orWhere(
                'crm_leads.id',
                3898
            );
        });

        // LEAD_WORKSPACE_OPERATIONAL_CUTOFF_V2
        //
        // Hide every lead received before 28 July 2026.
        // The only verified legacy exception is lead 3898,
        // assigned to Zoya on 28 July 2026.
        $query->where(function (Builder $operationalLead): void {
            $operationalLead
                ->whereRaw(
                    'COALESCE('
                    .'crm_leads.first_inquiry_at, '
                    .'crm_leads.created_at'
                    .') >= ?',
                    ['2026-07-28 00:00:00']
                )
                ->orWhere(
                    'crm_leads.id',
                    3898
                );
        });


        if (Schema::hasTable('whatsapp_conversations') && Schema::hasColumn('crm_leads', 'whatsapp_conversation_id')) {
            $query->leftJoin('whatsapp_conversations', 'whatsapp_conversations.id', '=', 'crm_leads.whatsapp_conversation_id');
        }

        if (! $this->canManageAllLeads($request)) {
            $query->where('crm_leads.assigned_agent_id', $user->id);
        } elseif ($agentId) {
            $query->where('crm_leads.assigned_agent_id', $agentId);
        }

        if ($assignment === 'assigned') {
            $query->whereNotNull('crm_leads.assigned_agent_id');
        } elseif ($assignment === 'unassigned') {
            $query->whereNull('crm_leads.assigned_agent_id');
        }

        $this->excludeDeletedAndArchived($query);

        // Preserve non-WhatsApp leads. For WhatsApp sources, include
        // only leads linked with the current Telnyx integration.
        $query->where(function (Builder $leadScope): void {
            $leadScope
                ->whereRaw(
                    "LOWER(TRIM(COALESCE(crm_leads.source, ''))) NOT IN (?, ?)",
                    ['whatsapp', 'whatsapp_campaign_response']
                )
                ->orWhereExists(function (Builder $liveLead): void {
                    $liveLead->selectRaw('1')
                        ->from(
                            'whatsapp_conversations as current_telnyx_conversations'
                        )
                        ->join(
                            'whatsapp_messages as current_telnyx_messages',
                            'current_telnyx_messages.conversation_id',
                            '=',
                            'current_telnyx_conversations.id'
                        )
                        ->where(function (Builder $link): void {
                            $link
                                ->whereColumn(
                                    'current_telnyx_conversations.lead_id',
                                    'crm_leads.id'
                                )
                                ->orWhereColumn(
                                    'current_telnyx_conversations.id',
                                    'crm_leads.whatsapp_conversation_id'
                                );
                        })
                        ->where(
                            'current_telnyx_messages.message_type',
                            'whatsapp'
                        )
                        ->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(current_telnyx_messages.payload, '$.provider')) = ?",
                            ['telnyx']
                        );
                });
        });

        if ($scope !== 'all') {
            $this->onlyActive($query);
        }

        if ($scope === 'needs_attention') {
            $this->onlyNeedsAttention($query);
        }

        if ($search !== '') {
            $digits = preg_replace('/\D+/', '', $search) ?: '';
            $query->where(function (Builder $nested) use ($search, $digits): void {
                $term = '%'.$search.'%';
                $nested->where('crm_leads.name', 'like', $term)
                    ->orWhere('crm_leads.email', 'like', $term)
                    ->orWhere('crm_leads.destination', 'like', $term)
                    ->orWhere('crm_leads.source', 'like', $term)
                    ->orWhere('crm_leads.latest_message', 'like', $term);

                if ($digits !== '') {
                    $nested->orWhere('crm_leads.normalized_phone', 'like', '%'.$digits.'%')
                        ->orWhere('crm_leads.phone', 'like', '%'.$digits.'%');
                }
            });
        }

        return $query;
    }

    private function stats(Builder $query): array
    {
        return [
            'total' => (clone $query)->count('crm_leads.id'),
            'customer_waiting' => $this->customerWaiting(clone $query)->count('crm_leads.id'),
            'overdue' => (clone $query)
                ->whereNotNull('crm_leads.follow_up_due_at')
                ->where('crm_leads.follow_up_due_at', '<', now())
                ->count('crm_leads.id'),
            'untouched' => (clone $query)
                ->whereNull('crm_leads.first_response_at')
                ->whereNull('crm_leads.last_agent_message_at')
                ->count('crm_leads.id'),
            'unassigned' => (clone $query)->whereNull('crm_leads.assigned_agent_id')->count('crm_leads.id'),
        ];
    }

    private function whatsappCoverage(): array
    {
        if (! Schema::hasTable('whatsapp_conversations') || ! Schema::hasTable('whatsapp_messages')) {
            return [
                'inbound_whatsapp_conversations' => 0,
                'unlinked_whatsapp_conversations' => 0,
            ];
        }

        $inbound = DB::table('whatsapp_conversations')
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('whatsapp_messages')
                    ->whereColumn('whatsapp_messages.conversation_id', 'whatsapp_conversations.id')
                    ->where('whatsapp_messages.direction', 'inbound')
                    ->where('whatsapp_messages.message_type', 'whatsapp')
                    ->whereRaw(
                        "JSON_UNQUOTE(JSON_EXTRACT(whatsapp_messages.payload, '$.provider')) = ?",
                        ['telnyx']
                    );
            });

        $unlinked = clone $inbound;
        $unlinked->whereNotExists(function (Builder $query): void {
            $query->selectRaw('1')
                ->from('crm_leads')
                ->whereColumn('crm_leads.whatsapp_conversation_id', 'whatsapp_conversations.id');
        });

        if (Schema::hasColumn('whatsapp_conversations', 'lead_id')) {
            $unlinked->whereNull('whatsapp_conversations.lead_id');
        }

        return [
            'inbound_whatsapp_conversations' => (clone $inbound)->count(),
            'unlinked_whatsapp_conversations' => $unlinked->count(),
        ];
    }

    private function decorateLeads(Collection $leads): Collection
    {
        $leadIds = $leads->pluck('id')->all();
        $lastActivities = $leadIds === [] || ! Schema::hasTable('lead_communication_activities')
            ? collect()
            : DB::table('lead_communication_activities')
                ->select('lead_id', DB::raw('MAX(occurred_at) as last_activity_at'))
                ->whereIn('lead_id', $leadIds)
                ->groupBy('lead_id')
                ->pluck('last_activity_at', 'lead_id');

        $now = now();

        return $leads->map(function (object $lead) use ($lastActivities, $now): object {
            $receivedAt = $lead->first_inquiry_at ?: $lead->created_at;
            $lastActivityAt = $lastActivities[$lead->id]
                ?? $lead->last_customer_message_at
                ?? $lead->last_agent_message_at
                ?? $lead->last_message_at
                ?? $receivedAt;

            $customerWaiting = $this->isCustomerWaiting($lead);
            $overdue = filled($lead->follow_up_due_at) && Carbon::parse($lead->follow_up_due_at)->lt($now);
            $untouched = blank($lead->first_response_at) && blank($lead->last_agent_message_at);
            $untouchedOver60 = $untouched
                && filled($lead->assigned_at)
                && Carbon::parse($lead->assigned_at)->diffInMinutes($now, false) > 60;

            [$recommendedAction, $recommendedReason] = match (true) {
                $customerWaiting => ['Reply to customer', 'The latest customer message is waiting for an agent reply.'],
                $overdue => ['Complete follow-up', 'The scheduled follow-up time has passed.'],
                $untouchedOver60 => ['Make first contact', 'The assigned lead has no tracked outbound reply after 60 minutes.'],
                $untouched => ['Start first contact', 'No tracked outbound communication exists yet.'],
                default => ['Review latest activity', 'Keep the next follow-up and customer status up to date.'],
            };

            $lead->received_at = $receivedAt;
            $lead->last_activity_at = $lastActivityAt;
            $lead->next_follow_up = $lead->follow_up_due_at;
            $lead->customer_waiting = $customerWaiting;
            $lead->overdue = $overdue;
            $lead->untouched = $untouched;
            $lead->untouched_over_60_minutes = $untouchedOver60;
            $lead->needs_attention = $customerWaiting || $overdue || $untouchedOver60;
            $lead->priority = $customerWaiting ? 'customer_waiting' : ($overdue ? 'overdue' : ($untouchedOver60 ? 'untouched' : 'normal'));
            $lead->recommended_action = $recommendedAction;
            $lead->recommended_reason = $recommendedReason;
            $lead->whatsapp_conversation_exists = filled($lead->linked_whatsapp_conversation_id ?? null);
            $lead->whatsapp_link_status = $lead->whatsapp_conversation_exists ? 'linked' : 'missing';

            return $lead;
        })->values();
    }

    private function selectColumns(): array
    {
        $columns = [
            'crm_leads.id',
            'crm_leads.name',
            'crm_leads.phone',
            'crm_leads.normalized_phone',
            'crm_leads.email',
            'crm_leads.destination',
            'crm_leads.source',
            'crm_leads.stage',
            'crm_leads.inquiry_status',
            'crm_leads.close_status',
            'crm_leads.assigned_agent_id',
            'crm_leads.first_inquiry_at',
            'crm_leads.assigned_at',
            'crm_leads.first_response_at',
            'crm_leads.follow_up_status',
            'crm_leads.follow_up_due_at',
            'crm_leads.last_message_at',
            'crm_leads.last_customer_message_at',
            'crm_leads.last_agent_message_at',
            'crm_leads.latest_message',
            'crm_leads.created_at',
            'crm_leads.updated_at',
            'users.name as assigned_agent_name',
        ];

        if (Schema::hasTable('whatsapp_conversations') && Schema::hasColumn('crm_leads', 'whatsapp_conversation_id')) {
            $columns[] = 'whatsapp_conversations.id as linked_whatsapp_conversation_id';
            if (Schema::hasColumn('whatsapp_conversations', 'status')) {
                $columns[] = 'whatsapp_conversations.status as whatsapp_conversation_status';
            }
            if (Schema::hasColumn('whatsapp_conversations', 'unread_count')) {
                $columns[] = 'whatsapp_conversations.unread_count as whatsapp_unread_count';
            }
        } elseif (Schema::hasColumn('crm_leads', 'whatsapp_conversation_id')) {
            $columns[] = 'crm_leads.whatsapp_conversation_id as linked_whatsapp_conversation_id';
        }

        return $columns;
    }

    private function onlyActive(Builder $query): void
    {
        foreach (['inquiry_status', 'close_status', 'stage'] as $column) {
            $placeholders = implode(',', array_fill(0, count(self::CLOSED_STATUSES), '?'));
            $query->where(function (Builder $nested) use ($column, $placeholders): void {
                $nested->whereNull('crm_leads.'.$column)
                    ->orWhereRaw('LOWER(TRIM(crm_leads.'.$column.")) NOT IN ({$placeholders})", self::CLOSED_STATUSES);
            });
        }
    }

    private function onlyNeedsAttention(Builder $query): void
    {
        $query->where(function (Builder $nested): void {
            $this->customerWaiting($nested)
                ->orWhere(function (Builder $overdue): void {
                    $overdue->whereNotNull('crm_leads.follow_up_due_at')
                        ->where('crm_leads.follow_up_due_at', '<', now());
                })
                ->orWhere(function (Builder $untouched): void {
                    $untouched->whereNull('crm_leads.first_response_at')
                        ->whereNull('crm_leads.last_agent_message_at')
                        ->whereNotNull('crm_leads.assigned_at')
                        ->where('crm_leads.assigned_at', '<', now()->subMinutes(60));
                });
        });
    }

    private function customerWaiting(Builder $query): Builder
    {
        return $query->where(function (Builder $nested): void {
            $nested->whereIn('crm_leads.follow_up_status', ['customer_replied', 'agent_reply_pending'])
                ->orWhere(function (Builder $messages): void {
                    $messages->whereNotNull('crm_leads.last_customer_message_at')
                        ->where(function (Builder $agent): void {
                            $agent->whereNull('crm_leads.last_agent_message_at')
                                ->orWhereColumn('crm_leads.last_customer_message_at', '>', 'crm_leads.last_agent_message_at');
                        });
                });
        });
    }

    private function isCustomerWaiting(object $lead): bool
    {
        if (in_array($lead->follow_up_status ?? null, ['customer_replied', 'agent_reply_pending'], true)) {
            return true;
        }

        if (blank($lead->last_customer_message_at ?? null)) {
            return false;
        }

        return blank($lead->last_agent_message_at ?? null)
            || Carbon::parse($lead->last_customer_message_at)->gt(Carbon::parse($lead->last_agent_message_at));
    }

    private function priorityOrderSql(): string
    {
        return "CASE
            WHEN crm_leads.follow_up_status IN ('customer_replied', 'agent_reply_pending') THEN 0
            WHEN crm_leads.last_customer_message_at IS NOT NULL
                AND (crm_leads.last_agent_message_at IS NULL OR crm_leads.last_customer_message_at > crm_leads.last_agent_message_at) THEN 0
            WHEN crm_leads.follow_up_due_at IS NOT NULL AND crm_leads.follow_up_due_at < CURRENT_TIMESTAMP THEN 1
            WHEN crm_leads.first_response_at IS NULL AND crm_leads.last_agent_message_at IS NULL
                AND crm_leads.assigned_at IS NOT NULL THEN 2
            ELSE 3 END";
    }

    private function excludeDeletedAndArchived(Builder $query): void
    {
        if (Schema::hasColumn('crm_leads', 'deleted_at')) {
            $query->whereNull('crm_leads.deleted_at');
        }

        if (Schema::hasColumn('crm_leads', 'archived_at')) {
            $query->whereNull('crm_leads.archived_at');
        }
    }

    private function canManageAllLeads(Request $request): bool
    {
        $user = $request->user();

        return (bool) ($user && (! $user->isAgent() || $user->isInquiryManager()));
    }

    private function activeAgents(): Collection
    {
        return DB::table('users')
            ->where('role', 'Agent')
            ->when(Schema::hasColumn('users', 'is_active'), fn (Builder $query) => $query->where('is_active', true))
            ->where(function (Builder $query): void {
                $query->whereNull('status')
                    ->orWhereRaw("LOWER(status) NOT IN ('inactive', 'disabled', 'deleted')");
            })
            ->orderBy('name')
            ->get(['id', 'name']);
    }
}
