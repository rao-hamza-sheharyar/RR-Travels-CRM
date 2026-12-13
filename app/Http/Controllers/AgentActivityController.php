<?php

namespace App\Http\Controllers;

use App\Services\CurrentTelnyxLeadScope;
use App\Services\OmnichannelActivityService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AgentActivityController extends Controller
{
    private const TRACKING_STARTED_AT = '2026-07-08 00:00:00';

    public function __construct(private OmnichannelActivityService $activities) {}

    public function summary(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $filters = $this->filters($request);
        $agents = $this->agents($filters['agent_id']);
        $inventoryLeads = $this->filteredLeads($filters);
        $performanceLeads = $this->performanceLeads($inventoryLeads, $filters);
        $activities = $this->activitiesForLeads($performanceLeads->pluck('id')->all(), $filters);
        $calls = $this->callDurations($performanceLeads->pluck('id')->all(), $filters);
        $leadMetrics = $this->leadMetrics($performanceLeads, $activities, $calls);
        $coverage = $this->dataCoverage($inventoryLeads, $performanceLeads);

        $agentCards = $agents->map(function ($agent) use ($leadMetrics, $activities) {
            $rows = $leadMetrics->where('assigned_agent_id', $agent->id)->values();

            return $this->agentSummary($agent, $rows, $activities->where('agent_id', $agent->id)->values());
        })->values();
        $totals = $this->overallTotals($agentCards);

        return response()->json([
            'filters' => $this->serializableFilters($filters),
            'data_freshness' => [
                'generated_at' => now()->toIso8601String(),
                'last_activity_at' => $totals['last_activity_at'],
                'tracking_started_at' => self::TRACKING_STARTED_AT,
            ],
            'coverage' => $coverage,
            'totals' => $totals,
            'alerts' => $this->alertStrip($leadMetrics, $totals),
            'insights' => $this->insights($agentCards, $leadMetrics, $coverage),
            'agents' => $agentCards,
        ]);
    }

    public function agent(Request $request, int $agent): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $filters = $this->filters($request);
        $filters['agent_id'] = $agent;
        $agentRecord = $this->agents($agent)->first();
        abort_unless($agentRecord, 404, 'Agent not found.');

        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(10, (int) $request->query('per_page', 25)));
        $inventoryLeads = $this->filteredLeads($filters);
        $performanceLeads = $this->performanceLeads($inventoryLeads, $filters);
        $activities = $this->activitiesForLeads($performanceLeads->pluck('id')->all(), $filters);
        $calls = $this->callDurations($performanceLeads->pluck('id')->all(), $filters);
        $leadMetrics = $this->leadMetrics($performanceLeads, $activities, $calls);
        $filteredMetrics = $this->applyPriorityTab($leadMetrics, $filters['priority']);
        $sortedMetrics = $this->sortByUrgency($filteredMetrics)->values();

        $paginator = new LengthAwarePaginator(
            $sortedMetrics->slice(($page - 1) * $perPage, $perPage)->values(),
            $sortedMetrics->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return response()->json([
            'agent' => $agentRecord,
            'coverage' => $this->dataCoverage($inventoryLeads, $performanceLeads),
            'summary' => $this->agentSummary($agentRecord, $leadMetrics, $activities),
            'leads' => $paginator->items(),
            'meta' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'priority' => $filters['priority'],
            ],
        ]);
    }

    public function timeline(Request $request, int $lead): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $record = DB::table('crm_leads')->where('id', $lead)->first();
        abort_unless($record, 404, 'Lead not found.');

        return response()->json([
            'lead' => $record,
            'timeline' => $this->activities->timeline($lead, 250)->map(function ($event) {
                $metadata = is_string($event->metadata ?? null) ? json_decode($event->metadata, true) : (array) ($event->metadata ?? []);
                $event->duration_human = $event->channel === 'call' && isset($metadata['duration_seconds'])
                    ? $this->humanDuration((int) $metadata['duration_seconds'])
                    : null;
                $event->action_label = $this->actionLabel((string) $event->channel, (string) $event->direction, (string) $event->status);
                unset($event->metadata);

                return $event;
            }),
        ]);
    }

    private function authorizeSuperAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'Super Admin', 403, 'Super Admin access required.');
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'agent_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:80'],
            'channel' => ['nullable', 'string', 'in:whatsapp,sms,call,email'],
            'search' => ['nullable', 'string', 'max:120'],
            'priority' => ['nullable', 'string', 'in:needs_attention,customer_waiting,untouched,overdue,all'],
        ]);

        return [
            'date_from' => isset($data['date_from']) ? Carbon::parse($data['date_from'])->startOfDay() : now()->subDays(30)->startOfDay(),
            'date_to' => isset($data['date_to']) ? Carbon::parse($data['date_to'])->endOfDay() : now()->endOfDay(),
            'agent_id' => isset($data['agent_id']) ? (int) $data['agent_id'] : null,
            'status' => trim((string) ($data['status'] ?? '')),
            'channel' => trim((string) ($data['channel'] ?? '')),
            'search' => trim((string) ($data['search'] ?? '')),
            'priority' => trim((string) ($data['priority'] ?? 'needs_attention')) ?: 'needs_attention',
        ];
    }

    private function serializableFilters(array $filters): array
    {
        return [
            ...$filters,
            'date_from' => $filters['date_from']->toDateString(),
            'date_to' => $filters['date_to']->toDateString(),
        ];
    }

    private function trackingStartedAt(): Carbon
    {
        return Carbon::parse(self::TRACKING_STARTED_AT);
    }

    private function agents(?int $agentId = null): Collection
    {
        return DB::table('users')
            ->where('role', 'Agent')
            ->when($agentId, fn ($query) => $query->where('id', $agentId))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'status', 'last_seen_at']);
    }

    private function filteredLeads(array $filters): Collection
    {
        $search = $filters['search'];
        $digits = preg_replace('/\D+/', '', $search) ?: '';
        $status = strtolower($filters['status']);

        // CURRENT_TELNYX_AGENT_ACTIVITY_SCOPE:
        return CurrentTelnyxLeadScope::apply(
            DB::table('crm_leads')
        )
            ->leftJoin('users', 'users.id', '=', 'crm_leads.assigned_agent_id')
            ->whereNotNull('crm_leads.assigned_agent_id')
            // AGENT_ACTIVITY_OPERATIONAL_SCOPE_V3
            //
            // Operational leads visible from
            // 28 July 2026 onward, plus the
            // verified Zoya legacy exception.
            ->where(function ($operational): void {
                $operational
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
            })
            ->where(function ($leadScope): void {
                $leadScope
                    ->whereRaw(
                        "LOWER(TRIM(COALESCE(crm_leads.source, ''))) NOT IN (?, ?)",
                        ['whatsapp', 'whatsapp_campaign_response']
                    )
                    ->orWhereExists(function ($liveLead): void {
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
                            ->where(function ($link): void {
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
            })
            ->when($filters['agent_id'], fn ($query) => $query->where('crm_leads.assigned_agent_id', $filters['agent_id']))
            ->when($search !== '', function ($query) use ($search, $digits) {
                $query->where(function ($nested) use ($search, $digits) {
                    $nested->where('crm_leads.name', 'like', '%'.$search.'%')
                        ->orWhere('crm_leads.email', 'like', '%'.$search.'%')
                        ->orWhere('crm_leads.phone', 'like', '%'.$search.'%')
                        ->orWhere('crm_leads.destination', 'like', '%'.$search.'%');
                    if ($digits !== '') {
                        $nested->orWhere('crm_leads.normalized_phone', $digits);
                    }
                });
            })
            ->when($status !== '', function ($query) use ($status) {
                $query->where(function ($nested) use ($status) {
                    $nested->whereRaw('LOWER(COALESCE(crm_leads.inquiry_status, "")) = ?', [$status])
                        ->orWhereRaw('LOWER(COALESCE(crm_leads.stage, "")) = ?', [$status]);
                });
            })
            // AGENT_ACTIVITY_PERIOD_RELEVANCE_V2
            // Include leads assigned in the period OR worked in the
            // period, so older assignments with current activity are
            // not silently omitted from the agent queue.
            ->where(function ($period) use ($filters): void {
                $period->whereBetween('crm_leads.assigned_at', [$filters['date_from'], $filters['date_to']])
                    ->orWhereBetween('crm_leads.last_message_at', [$filters['date_from'], $filters['date_to']])
                    ->orWhereBetween('crm_leads.follow_up_due_at', [$filters['date_from'], $filters['date_to']]);

                if (Schema::hasTable('lead_communication_activities')) {
                    $period->orWhereExists(function ($activity) use ($filters): void {
                        $activity->selectRaw('1')
                            ->from('lead_communication_activities')
                            ->whereColumn('lead_communication_activities.lead_id', 'crm_leads.id')
                            ->whereBetween('lead_communication_activities.occurred_at', [$filters['date_from'], $filters['date_to']])
                            ->whereRaw("LOWER(COALESCE(lead_communication_activities.status, '')) <> 'simulated'");
                    });
                }
            })
            ->get([
                'crm_leads.id', 'crm_leads.name', 'crm_leads.phone', 'crm_leads.normalized_phone', 'crm_leads.email',
                'crm_leads.destination', 'crm_leads.source', 'crm_leads.stage', 'crm_leads.inquiry_status',
                'crm_leads.assigned_agent_id', 'crm_leads.assigned_at', 'crm_leads.first_inquiry_at',
                'crm_leads.follow_up_due_at', 'crm_leads.last_message_at', 'crm_leads.created_at',
                'users.name as agent_name', 'users.role as assigned_user_role',
            ])->values();
    }

    private function performanceLeads(Collection $leads, array $filters): Collection
    {
        $trackingStartedAt = $this->trackingStartedAt();

        return $leads->filter(function ($lead) use ($trackingStartedAt, $filters) {
            if (($lead->assigned_user_role ?? null) !== 'Agent' || ! $lead->assigned_at) {
                return false;
            }

            $assignedAt = Carbon::parse($lead->assigned_at);

            return $assignedAt->gte($trackingStartedAt)
                && $assignedAt->lte($filters['date_to']);
        })->values();
    }

    private function dataCoverage(Collection $inventoryLeads, Collection $performanceLeads): array
    {
        $trackingStartedAt = $this->trackingStartedAt();
        $agentAssigned = $inventoryLeads->filter(fn ($lead) => ($lead->assigned_user_role ?? null) === 'Agent');
        $historical = $agentAssigned->filter(fn ($lead) => $lead->assigned_at && Carbon::parse($lead->assigned_at)->lt($trackingStartedAt));
        $nonAgent = $inventoryLeads->filter(fn ($lead) => ($lead->assigned_user_role ?? null) !== 'Agent');

        return [
            'tracking_started_at' => self::TRACKING_STARTED_AT,
            'performance_assigned' => $performanceLeads->count(),
            'historical_assigned' => $historical->count(),
            'historical_untracked' => $historical->count(),
            'non_agent_assignments' => $nonAgent->count(),
            'provider_tracking_incomplete' => true,
            'notes' => [
                'Tracking active since 8 July 2026.',
                'Historical leads are excluded from performance SLA.',
                'Provider tracking is currently incomplete, so historical leads are not treated as agent inactivity.',
            ],
        ];
    }

    private function activitiesForLeads(array $leadIds, array $filters): Collection
    {
        if ($leadIds === []) {
            return collect();
        }

        return DB::table('lead_communication_activities')
            ->whereIn('lead_id', $leadIds)
            ->where('occurred_at', '>=', self::TRACKING_STARTED_AT)
            ->where('occurred_at', '<=', $filters['date_to'])
            ->when($filters['channel'] !== '', fn ($query) => $query->where('channel', $filters['channel']))
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();
    }

    private function callDurations(array $leadIds, array $filters): Collection
    {
        // AGENT_ACTIVITY_TELNYX_CALL_DURATION_V2
        if ($leadIds === [] || ! Schema::hasTable('telnyx_call_sessions')) {
            return collect();
        }

        return DB::table('telnyx_call_sessions')
            ->whereIn('lead_id', $leadIds)
            ->whereNotNull('ended_at')
            ->where('created_at', '>=', self::TRACKING_STARTED_AT)
            ->where('created_at', '<=', $filters['date_to'])
            ->get([
                'lead_id',
                'bridged_at',
                'customer_answered_at',
                'agent_answered_at',
                'ended_at',
            ])
            ->groupBy('lead_id')
            ->map(function (Collection $sessions): int {
                return (int) $sessions->sum(function ($session): int {
                    $startedAt = $session->bridged_at
                        ?: $session->customer_answered_at
                        ?: $session->agent_answered_at;

                    if (! $startedAt || ! $session->ended_at) {
                        return 0;
                    }

                    return max(
                        0,
                        Carbon::parse($startedAt)->diffInSeconds(
                            Carbon::parse($session->ended_at),
                            false
                        )
                    );
                });
            });
    }

    private function leadMetrics(Collection $leads, Collection $activities, Collection $callDurations): Collection
    {
        $now = now();
        $byLead = $activities->groupBy('lead_id');

        return $leads->map(function ($lead) use ($byLead, $callDurations, $now) {
            $assignedAt = Carbon::parse($lead->assigned_at);
            $events = $byLead->get($lead->id, collect())
                ->filter(fn ($event) => Carbon::parse($event->occurred_at)->gte($assignedAt) && Carbon::parse($event->occurred_at)->gte($this->trackingStartedAt()))
                ->sortBy([['occurred_at', 'asc'], ['id', 'asc']])
                ->values();
            $outbound = $events->where('direction', 'outbound')->values();
            $inbound = $events->where('direction', 'inbound')->values();
            $firstOutbound = $outbound->first();
            $latest = $events->last();
            $latestInbound = $inbound->last();
            $latestOutbound = $outbound->last();
            $responseMinutes = $firstOutbound
                ? $assignedAt->diffInMinutes(Carbon::parse($firstOutbound->occurred_at), false)
                : null;
            $validResponseMinutes = $responseMinutes !== null && $responseMinutes >= 0 ? $responseMinutes : null;
            $statusText = strtolower(trim(($lead->inquiry_status ?? '').' '.($lead->stage ?? '')));
            $converted = str_contains($statusText, 'converted') || str_contains($statusText, 'completed') || str_contains($statusText, 'ticket issued');
            $lost = str_contains($statusText, 'lost') || str_contains($statusText, 'not interested') || str_contains($statusText, 'invalid') || str_contains($statusText, 'duplicate');
            $closed = $converted || $lost || str_contains($statusText, 'closed');
            $minutesSinceAssigned = $assignedAt->diffInMinutes($now, false);
            $waitingMinutes = $latestInbound ? Carbon::parse($latestInbound->occurred_at)->diffInMinutes($now, false) : null;
            $riskFlags = [];

            // AGENT_ACTIVITY_OPEN_LEAD_RISK_V3
            if (! $closed && $outbound->isEmpty()) $riskFlags[] = 'no_tracked_outbound';
            if (! $closed && $outbound->isEmpty() && $minutesSinceAssigned > 60) $riskFlags[] = 'untouched_over_60m';
            if (! $closed && $validResponseMinutes !== null && $validResponseMinutes > 60) $riskFlags[] = 'first_response_late';
            if (! $closed && $lead->follow_up_due_at && Carbon::parse($lead->follow_up_due_at)->lt($now)) $riskFlags[] = 'follow_up_overdue';
            if (! $closed && $latestInbound && (! $latestOutbound || Carbon::parse($latestInbound->occurred_at)->gt(Carbon::parse($latestOutbound->occurred_at)))) $riskFlags[] = 'customer_waiting';
            if (! $closed && $latest && Carbon::parse($latest->occurred_at)->diffInHours($now) >= 48) $riskFlags[] = 'stale_48h';
            if (! $closed && $latest && Carbon::parse($latest->occurred_at)->diffInHours($now) >= 24) $riskFlags[] = 'no_recent_activity';

            $highRisk = count(array_intersect($riskFlags, ['customer_waiting', 'untouched_over_60m', 'follow_up_overdue', 'stale_48h'])) >= 2;
            if ($highRisk) $riskFlags[] = 'high_risk';

            return [
                'id' => $lead->id,
                'name' => $lead->name,
                'phone' => $lead->phone,
                'email' => $lead->email,
                'destination' => $lead->destination,
                'source' => $lead->source,
                'stage' => $lead->stage,
                'inquiry_status' => $lead->inquiry_status,
                'assigned_agent_id' => $lead->assigned_agent_id,
                'agent_name' => $lead->agent_name,
                'assigned_at' => $lead->assigned_at,
                'received_at' => $lead->first_inquiry_at ?: $lead->created_at,
                'first_activity_at' => $firstOutbound?->occurred_at,
                'last_activity_at' => $latest?->occurred_at,
                'next_follow_up' => $lead->follow_up_due_at,
                'first_response_minutes' => $validResponseMinutes,
                'first_response_human' => $validResponseMinutes === null ? 'No tracked data' : $this->humanDuration($validResponseMinutes * 60),
                'waiting_minutes' => $waitingMinutes,
                'waiting_human' => $waitingMinutes === null ? 'No tracked data' : $this->humanDuration($waitingMinutes * 60),
                'channel_counts' => [
                    'whatsapp' => $events->where('channel', 'whatsapp')->count(),
                    'sms' => $events->where('channel', 'sms')->count(),
                    'call' => $events->where('channel', 'call')->count(),
                    'email' => $events->where('channel', 'email')->count(),
                ],
                'call_duration_seconds' => (int) ($callDurations[$lead->id] ?? 0),
                'risk_flags' => array_values(array_unique($riskFlags)),
                'current_status' => $lead->inquiry_status ?: $lead->stage,
                'conversion_state' => $converted ? 'converted' : ($lost ? 'lost' : 'open'),
                'contacted' => $outbound->isNotEmpty(),
                'untouched' => ! $closed && $outbound->isEmpty(),
                'untouched_over_60_minutes' => in_array('untouched_over_60m', $riskFlags, true),
                'customer_waiting' => in_array('customer_waiting', $riskFlags, true),
                'overdue' => in_array('follow_up_overdue', $riskFlags, true),
                'stale' => in_array('stale_48h', $riskFlags, true),
                'high_risk' => in_array('high_risk', $riskFlags, true),
                'converted' => $converted,
                'lost' => $lost,
                'tracking_status' => 'tracked_period',
                'tracking_confidence' => $outbound->isNotEmpty() || $events->isNotEmpty() ? 'reliable' : 'limited',
            ];
        })->values();
    }

    private function applyPriorityTab(Collection $rows, string $priority): Collection
    {
        return match ($priority) {
            'customer_waiting' => $rows->where('customer_waiting', true)->values(),
            'untouched' => $rows->where('untouched', true)->values(),
            'overdue' => $rows->where('overdue', true)->values(),
            'all' => $rows->values(),
            default => $rows->filter(fn ($row) => count(array_intersect($row['risk_flags'], ['customer_waiting', 'untouched_over_60m', 'follow_up_overdue', 'stale_48h', 'high_risk'])) > 0)->values(),
        };
    }

    private function sortByUrgency(Collection $rows): Collection
    {
        return $rows->sortBy(function ($row) {
            $flags = $row['risk_flags'];
            $rank = in_array('customer_waiting', $flags, true) ? 1
                : (in_array('untouched_over_60m', $flags, true) ? 2
                    : (in_array('follow_up_overdue', $flags, true) ? 3
                        : (in_array('stale_48h', $flags, true) ? 4 : 5)));

            return sprintf('%02d-%s', $rank, $row['last_activity_at'] ?: $row['assigned_at'] ?: $row['received_at'] ?: '9999');
        });
    }

    private function agentSummary(object $agent, Collection $rows, Collection $activities = new Collection()): array
    {
        $contactedRows = $rows->where('contacted', true);
        $responseValues = $rows->pluck('first_response_minutes')->filter(fn ($value) => $value !== null && $value >= 0)->values();
        $assigned = $rows->count();
        $contacted = $contactedRows->count();
        $converted = $rows->where('converted', true)->count();
        $health = $assigned > 0 ? max(0, min(100, round(
            (($contacted / $assigned) * 45)
            + (($converted / $assigned) * 25)
            + (25 - min(25, $rows->where('customer_waiting', true)->count() * 5))
            + (5 - min(5, $rows->where('overdue', true)->count()))
        ))) : null;

        return [
            'agent_id' => $agent->id,
            'name' => $agent->name,
            'email' => $agent->email,
            'status' => $agent->status ?? null,
            'last_seen_at' => $agent->last_seen_at ?? null,
            'presence_status' => $this->presenceStatus($agent->last_seen_at ?? null),
            'last_seen_human' => $this->lastSeenHuman($agent->last_seen_at ?? null),
            'assigned' => $assigned,
            'contacted' => $contacted,
            'contacted_percent' => $assigned > 0 ? round(($contacted / $assigned) * 100, 1) : 0,
            'untouched' => $rows->where('untouched', true)->count(),
            'untouched_over_60_minutes' => $rows->where('untouched_over_60_minutes', true)->count(),
            'customer_waiting' => $rows->where('customer_waiting', true)->count(),
            'overdue' => $rows->where('overdue', true)->count(),
            'stale' => $rows->where('stale', true)->count(),
            'high_risk' => $rows->where('high_risk', true)->count(),
            'converted' => $converted,
            'conversion_rate' => $assigned > 0 ? round(($converted / $assigned) * 100, 1) : 0,
            'lost' => $rows->where('lost', true)->count(),
            'untracked_history' => 0,
            'whatsapp' => $rows->sum(fn ($row) => $row['channel_counts']['whatsapp']),
            'sms' => $rows->sum(fn ($row) => $row['channel_counts']['sms']),
            'calls' => $rows->sum(fn ($row) => $row['channel_counts']['call']),
            'emails' => $rows->sum(fn ($row) => $row['channel_counts']['email']),
            'call_duration_seconds' => $rows->sum('call_duration_seconds'),
            'average_first_response_minutes' => $responseValues->isNotEmpty() ? round($responseValues->avg(), 1) : null,
            'average_first_response_human' => $responseValues->isNotEmpty() ? $this->humanDuration((int) round($responseValues->avg() * 60)) : 'No tracked data',
            'first_response_total_minutes' => $responseValues->sum(),
            'first_response_count' => $responseValues->count(),
            'last_activity_at' => $rows->pluck('last_activity_at')->filter()->sort()->last(),
            'health_score' => $health,
            'seven_day_trend' => $this->sevenDayTrend($activities),
        ];
    }

    private function overallTotals(Collection $agentCards): array
    {
        $responseCount = (int) $agentCards->sum('first_response_count');
        $responseTotal = (float) $agentCards->sum('first_response_total_minutes');
        $averageMinutes = $responseCount > 0 ? round($responseTotal / $responseCount, 1) : null;

        return [
            'agents' => $agentCards->count(),
            'total_agent_accounts' => $agentCards->count(),
            'online_agents' => $agentCards->where('presence_status', 'online')->count(),
            'away_agents' => $agentCards->where('presence_status', 'away')->count(),
            'offline_agents' => $agentCards->where('presence_status', 'offline')->count(),
            'assigned' => $agentCards->sum('assigned'),
            'contacted' => $agentCards->sum('contacted'),
            'contacted_percent' => $agentCards->sum('assigned') > 0 ? round(($agentCards->sum('contacted') / $agentCards->sum('assigned')) * 100, 1) : 0,
            'untouched' => $agentCards->sum('untouched'),
            'untouched_over_60_minutes' => $agentCards->sum('untouched_over_60_minutes'),
            'customer_waiting' => $agentCards->sum('customer_waiting'),
            'overdue' => $agentCards->sum('overdue'),
            'stale' => $agentCards->sum('stale'),
            'high_risk' => $agentCards->sum('high_risk'),
            'converted' => $agentCards->sum('converted'),
            'lost' => $agentCards->sum('lost'),
            'untracked_history' => 0,
            'whatsapp' => $agentCards->sum('whatsapp'),
            'sms' => $agentCards->sum('sms'),
            'calls' => $agentCards->sum('calls'),
            'emails' => $agentCards->sum('emails'),
            'call_duration_seconds' => $agentCards->sum('call_duration_seconds'),
            'average_first_response_minutes' => $averageMinutes,
            'average_first_response_human' => $averageMinutes === null ? 'No tracked data' : $this->humanDuration((int) round($averageMinutes * 60)),
            'last_activity_at' => $agentCards->pluck('last_activity_at')->filter()->sort()->last(),
        ];
    }

    // REALTIME_PRESENCE_THRESHOLDS_V1
    // ACCURATE_ACTIVITY_PRESENCE_V2
    private function presenceStatus(
        $lastSeenAt
    ): string {
        if (! $lastSeenAt) {
            return 'offline';
        }

        $lastSeenTimestamp =
            Carbon::parse($lastSeenAt)
                ->timestamp;

        $seconds = max(
            0,
            now()->timestamp
                - $lastSeenTimestamp
        );

        if ($seconds <= 30) {
            return 'online';
        }

        if ($seconds <= 75) {
            return 'away';
        }

        return 'offline';
    }

    private function lastSeenHuman($lastSeenAt): string
    {
        if (! $lastSeenAt) {
            return 'Never seen';
        }

        return Carbon::parse($lastSeenAt)->diffForHumans();
    }
    private function alertStrip(Collection $rows, array $totals): array
    {
        $assigned = (int) ($totals['assigned'] ?? 0);
        $clamp = fn (int $value) => min($assigned, $value);

        return [
            ['key' => 'customer_waiting', 'label' => 'Customers Waiting', 'count' => $clamp($rows->where('customer_waiting', true)->count())],
            ['key' => 'untouched', 'label' => 'No Tracked Outbound Over 60m', 'count' => $clamp($rows->where('untouched_over_60_minutes', true)->count())],
            ['key' => 'overdue', 'label' => 'Follow-ups Overdue', 'count' => $clamp($rows->where('overdue', true)->count())],
            ['key' => 'stale', 'label' => 'Stale Over 48h', 'count' => $clamp($rows->where('stale', true)->count())],
            ['key' => 'needs_attention', 'label' => 'High-Risk Leads', 'count' => $clamp($rows->where('high_risk', true)->count())],
        ];
    }

    private function insights(Collection $agents, Collection $rows, array $coverage): array
    {
        $insights = [];
        $waitingAgents = $agents->filter(fn ($agent) => $agent['customer_waiting'] > 0)->pluck('name')->take(3)->values()->all();
        if ($waitingAgents !== []) $insights[] = ['type' => 'warning', 'text' => implode(', ', $waitingAgents).' have tracked-period customers waiting for a reply.'];
        if ($rows->where('untouched_over_60_minutes', true)->count() > 0) $insights[] = ['type' => 'danger', 'text' => $rows->where('untouched_over_60_minutes', true)->count().' tracked-period leads have no CRM-recorded outbound after 60 minutes.'];
        if ($rows->where('overdue', true)->count() > 0) $insights[] = ['type' => 'warning', 'text' => 'Follow-up volume is overdue on '.$rows->where('overdue', true)->count().' tracked-period leads.'];
        if (($coverage['historical_untracked'] ?? 0) > 0) $insights[] = ['type' => 'info', 'text' => $coverage['historical_untracked'].' historical assignments are excluded from performance SLA.'];
        if ($insights === []) $insights[] = ['type' => 'good', 'text' => 'No urgent accountability risks detected for the selected tracked period.'];

        return $insights;
    }

    private function sevenDayTrend(Collection $activities): array
    {
        return collect(range(6, 0))->map(function ($offset) use ($activities) {
            $day = now()->subDays($offset)->toDateString();
            return [
                'date' => $day,
                'count' => $activities->filter(fn ($event) => Carbon::parse($event->occurred_at)->toDateString() === $day)->count(),
            ];
        })->values()->all();
    }

    private function humanDuration(?int $seconds): string
    {
        if ($seconds === null || $seconds < 0) {
            return 'No tracked data';
        }

        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) return max(1, $minutes).' min';
        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;
        if ($hours < 24) return $hours.'h'.($remainingMinutes ? ' '.$remainingMinutes.'m' : '');
        $days = intdiv($hours, 24);
        $remainingHours = $hours % 24;
        return $days.'d'.($remainingHours ? ' '.$remainingHours.'h' : '');
    }

    private function actionLabel(string $channel, string $direction, string $status): string
    {
        $channelLabel = ['whatsapp' => 'WhatsApp', 'sms' => 'SMS', 'call' => 'Call', 'email' => 'Email'][$channel] ?? ucfirst($channel);
        return trim($channelLabel.' '.($direction === 'inbound' ? 'received' : 'sent').' '.$status);
    }
}