<?php

namespace App\Http\Controllers;

use App\Services\CurrentTelnyxLeadScope;
use App\Services\LeadControlStatsService;
use App\Services\LeadInquiryService;
use App\Services\RbacService;
use App\Services\WhatsappMessageTextResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class InquiryController extends Controller
{
    private const ACTIVE_STATUSES = ['new', 'assigned', 'contacted', 'quoted', 'follow_up', 'pending'];

    private const CLOSE_STATUSES = ['converted', 'lost', 'not_interested', 'duplicate', 'invalid', 'draft'];

    public function __construct(
        private LeadInquiryService $inquiries,
        private LeadControlStatsService $leadControlStats,
        private WhatsappMessageTextResolver $messageTextResolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'inquiries', 'read'), 403);

        // INQUIRY_MANUAL_DATE_SEARCH_V1
        $user = $request->user();
        $role = trim((string) ($user?->role ?? ''));

        $isArfa = in_array(
            strtolower(trim((string) ($user?->email ?? ''))),
            ['arfa.malik@rrtravels.co.uk'],
            true
        ) || strtolower(trim((string) ($user?->name ?? ''))) === 'arfa malik';

        $canManualDateSearch =
            $isArfa
            || in_array(
                $role,
                [
                    'Super Admin',
                    'super_admin',
                    'Finance',
                    'Finance Team',
                ],
                true
            );

        $manualRequested =
            $canManualDateSearch
            && $request->string('manual_date')->toString() === '1';

        $manualDateInput = $manualRequested
            ? $request->validate([
                'date_from' => ['nullable', 'date_format:Y-m-d'],
                'date_to' => ['nullable', 'date_format:Y-m-d'],
            ])
            : [];

        $manualDateFrom =
            trim((string) ($manualDateInput['date_from'] ?? ''));

        $manualDateTo =
            trim((string) ($manualDateInput['date_to'] ?? ''));

        abort_if(
            $manualDateFrom !== ''
            && $manualDateTo !== ''
            && $manualDateTo < $manualDateFrom,
            422,
            'To Date cannot be earlier than From Date.'
        );

        $manualDateActive =
            $manualRequested
            && ($manualDateFrom !== '' || $manualDateTo !== '');

        $agentView = $user?->role === 'Agent' && ! $user->canViewAllInquiries();
        $period = $agentView
            ? 'my_assigned'
            : ($manualDateActive
                ? 'all'
                : (in_array($request->string('period')->toString(), ['today', 'yesterday', 'last_7_days', 'older', 'all'], true)
                    ? $request->string('period')->toString()
                    : 'today'));
        // INQUIRY_SUPER_ADMIN_SCOPE_FIX_V2
        $filters = $this->leadFilters(
            $request,
            $agentView ? 'all' : $period
        );

        // INQUIRIES_CURRENT_WHATSAPP_ONLY_V1
        // Only current live WhatsApp activity is
        // allowed in this operational view.
        $filters[
            'current_live_whatsapp_only'
        ] = true;

        // Full-access CRM roles must never be
        // restricted by assigned_agent_id.
        $roleHasFullAccess = in_array(
            $role,
            [
                'Super Admin',
                'super_admin',
                'Admin',
            ],
            true
        );

        $methodHasFullAccess =
            (bool) (
                $user
                && $user->canViewAllInquiries()
            );

        $canViewAll =
            $roleHasFullAccess
            || $methodHasFullAccess;

        $viewerId = $canViewAll
            ? null
            : $user?->id;

        $base = $this
            ->leadControlStats
            ->baseQuery(
                $filters,
                $viewerId,
                $canViewAll
            );

        if ($manualDateActive) {
            $inquiryDateExpression =
                'COALESCE('
                .'crm_leads.first_inquiry_at, '
                .'crm_leads.created_at'
                .')';

            if ($manualDateFrom !== '') {
                $base->whereRaw(
                    'DATE('.$inquiryDateExpression.') >= ?',
                    [$manualDateFrom]
                );
            }

            if ($manualDateTo !== '') {
                $base->whereRaw(
                    'DATE('.$inquiryDateExpression.') <= ?',
                    [$manualDateTo]
                );
            }
        } else {
            // LEAD_OPERATIONAL_CUTOFF_V1C_INDEX
            // ZOYA_VERIFIED_LEAD_EXCEPTION_V2_INDEX
            $base->where(function ($operationalLead): void {
                $operationalLead
                    ->whereRaw(
                        'COALESCE('
                        .'crm_leads.first_inquiry_at, '
                        .'crm_leads.created_at'
                        .') >= ?',
                        ['2026-07-28 00:00:00']
                    )
                    ->orWhere('crm_leads.id', 3898);
            });
        }

        if ($agentView) {
            $base->whereIn('crm_leads.inquiry_status', self::ACTIVE_STATUSES);
        }

        $query = (clone $base)
            ->leftJoin('users as assigned', 'assigned.id', '=', 'crm_leads.assigned_agent_id')
            ->leftJoin('users as handled', 'handled.id', '=', 'crm_leads.handled_by')
            ->select('crm_leads.*', 'assigned.name as assigned_agent_name', 'handled.name as handled_by_name');

        $perPage = min(100, max(1, (int) $request->query('per_page', $agentView ? 50 : 100)));
        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $query)->count();

        // AGENT_FRESH_ASSIGNMENT_PRIORITY_V1_20260914
        $freshAssignmentCutoff =
            now(
                (string) config(
                    'app.timezone',
                    'Europe/London'
                )
            )
                ->subHours(24)
                ->format('Y-m-d H:i:s');

        $leads = $query
            ->when(
                $agentView,
                fn ($q) => $q
                    ->orderByRaw(
                        "CASE "
                        ."WHEN crm_leads.assigned_at >= ? "
                        ."THEN 0 ELSE 1 END",
                        [
                            $freshAssignmentCutoff,
                        ]
                    )
                    ->orderByRaw(
                        "CASE "
                        ."WHEN crm_leads.assigned_at >= ? "
                        ."THEN crm_leads.assigned_at "
                        ."ELSE NULL END DESC",
                        [
                            $freshAssignmentCutoff,
                        ]
                    )
            )
            ->when($agentView, fn ($q) => $q->orderByRaw("CASE WHEN crm_leads.follow_up_status = 'overdue' THEN 0 WHEN crm_leads.follow_up_status = 'pending' THEN 1 ELSE 2 END"))
            ->when($agentView, fn ($q) => $q->orderByRaw("CASE WHEN crm_leads.follow_up_status IN ('overdue', 'pending') THEN crm_leads.follow_up_due_at ELSE NULL END ASC"))
            ->orderByRaw($this->activityDateExpression().' DESC')
            ->orderByDesc('crm_leads.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();
        $leads = $this->canonicalizeLeadRows($leads);
        $this->hydrateLatestWhatsappMessages($leads);
        $stats = $this->leadControlStats->topStats(clone $base);

        return response()->json([
            'stats' => $stats,
            'leads' => $leads,
            'groups' => $agentView ? $this->groupAgentLeads($leads) : null,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'showing' => min($total, $page * $perPage),
                'has_more' => $page * $perPage < $total,
            ],
            'period' => $period,
            'view_mode' => $agentView ? 'my_assigned' : 'period_filters',
            'can_assign' => $this->canAssignOperationalInquiries($request),
            'can_manage_followups' => $this->canManageFollowups($request),
            'can_manual_date_search' => $canManualDateSearch,
            'agents' =>
                $this->activeInquiryAgents(
                    $request
                ),
        ]);
    }

    private function canonicalizeLeadRows($leads)
    {
        $unique = $leads->values();
        $phones = $unique->map(fn ($lead) => $this->normalizedLeadPhone($lead))->filter()->unique()->values();
        $sourcesByPhone = $phones->isEmpty()
            ? collect()
            : DB::table('crm_leads')
                ->whereIn('normalized_phone', $phones)
                ->select('normalized_phone', 'source', 'source_badges')
                ->get()
                ->groupBy('normalized_phone')
                ->map(fn ($rows) => $rows->flatMap(function ($row) {
                    $sources = [$row->source];
                    if (filled($row->source_badges ?? null)) {
                        $decoded = json_decode((string) $row->source_badges, true);
                        if (is_array($decoded)) {
                            $sources = array_merge($sources, $decoded);
                        }
                    }

                    return $sources;
                })->filter()->unique()->values()->all());
        $conversationIds = $unique->pluck('whatsapp_conversation_id')->filter()->unique()->values();
        $conversationsById = $conversationIds->isEmpty() || ! Schema::hasTable('whatsapp_conversations')
            ? collect()
            : DB::table('whatsapp_conversations')->whereIn('id', $conversationIds)->get(['id', 'phone', 'lead_id'])->keyBy('id');
        $conversationsByPhone = $phones->isEmpty() || ! Schema::hasTable('whatsapp_conversations')
            ? collect()
            : DB::table('whatsapp_conversations')
                ->whereRaw($this->normalizedPhoneSql('phone').' IN ('.$phones->map(fn () => '?')->implode(',').')', $phones->all())
                ->orderByDesc(DB::raw('COALESCE(last_message_at, updated_at, created_at)'))
                ->get(['id', 'phone', 'lead_id'])
                ->groupBy(fn ($conversation) => preg_replace('/\D+/', '', (string) $conversation->phone) ?: '')
                ->map(fn ($rows) => $rows->count() === 1 ? $rows->first() : null)
                ->filter();

        return $unique->map(function ($lead) use ($sourcesByPhone, $conversationsById, $conversationsByPhone) {
            $phone = $this->normalizedLeadPhone($lead);
            $sources = $phone ? ($sourcesByPhone->get($phone) ?: [$lead->source]) : [$lead->source];
            $conversation = $lead->whatsapp_conversation_id ? $conversationsById->get($lead->whatsapp_conversation_id) : null;
            if (! $conversation && $phone && (string) ($lead->source ?? '') !== 'meta_ads') {
                $conversation = $conversationsByPhone->get($phone);
                if ($conversation && ! $lead->whatsapp_conversation_id) {
                    DB::table('crm_leads')->where('id', $lead->id)->whereNull('whatsapp_conversation_id')->update([
                        'whatsapp_conversation_id' => $conversation->id,
                        'updated_at' => now(),
                    ]);
                    if (Schema::hasColumn('whatsapp_conversations', 'lead_id') && blank($conversation->lead_id ?? null)) {
                        DB::table('whatsapp_conversations')->where('id', $conversation->id)->whereNull('lead_id')->update(['lead_id' => $lead->id, 'updated_at' => now()]);
                    }
                    $lead->whatsapp_conversation_id = $conversation->id;
                }
            }
            $hasConversation = (bool) $conversation;
            $sourceBadges = collect($sources)->map(fn ($source) => match ($source) {
                'whatsapp', 'whatsapp_campaign_response' => 'WhatsApp',
                'meta_ads', 'meta_lead_form' => 'Meta Ads',
                'google_sheet' => 'Google Sheet',
                default => ucfirst(str_replace('_', ' ', (string) $source)),
            })->unique()->values();
            $hasNonWhatsappSource = collect($sources)->contains(fn ($source) => ! in_array($source, ['whatsapp', 'whatsapp_campaign_response'], true));

            $lead->source_badges = $sourceBadges->all();
            $lead->normalized_phone_display = $phone ? '+'.$phone : null;
            $lead->whatsapp_conversation_exists = $hasConversation;
            $lead->whatsapp_link_status = $hasConversation ? 'linked' : 'missing';
            $lead->whatsapp_link_label = $hasConversation ? 'WhatsApp chat linked' : 'No WhatsApp chat yet';
            $lead->source_state_label = $hasConversation && $hasNonWhatsappSource
                ? 'Linked WhatsApp + '.$sourceBadges->reject(fn ($label) => $label === 'WhatsApp')->implode(' + ')
                : ($sourceBadges->implode(' + ') ?: 'Manual').' only';
            $lead->whatsapp_action_number = $phone ? '+'.$phone : null;

            return $lead;
        })->values();
    }

    private function normalizedLeadPhone(object $lead): string
    {
        return preg_replace('/\D+/', '', (string) ($lead->normalized_phone ?: $lead->phone ?: '')) ?: '';
    }

    private function normalizedPhoneSql(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, 'p:', ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '')";
    }

    private function leadIdentityKey(object $lead): string
    {
        foreach (['normalized_phone', 'phone', 'email'] as $field) {
            $value = trim((string) ($lead->{$field} ?? ''));
            if ($value !== '') {
                return strtolower($field.':'.$value);
            }
        }

        return 'lead:'.(int) $lead->id;
    }

    // TODAY_JOHN_ONE_CLICK_V1_20261014
    public function todayJohnPreview(
        Request $request
    ): JsonResponse {
        $this->authorizeTodayJohnBulk(
            $request
        );

        $period = $this->todayJohnPeriod($request);

        $john =
            $this->todayJohnUser();

        return response()->json([
            'date' => now(
                (string) config('app.timezone', 'Europe/London')
            )->startOfDay()
                ->subDays($period === 'yesterday' ? 1 : 0)
                ->format('Y-m-d'),
            'period' => $period,

            'john' => [
                'id' => (int) $john->id,
                'name' => (string) $john->name,
                'role' => (string) $john->role,
            ],

            ...$this->todayJohnSummary(
                (int) $john->id,
                $period
            ),
        ]);
    }

    public function assignTodayToJohn(
        Request $request
    ): JsonResponse {
        $this->authorizeTodayJohnBulk(
            $request
        );

        $period = $this->todayJohnPeriod($request);

        $actor =
            $request->user();

        abort_unless(
            $actor,
            401
        );

        $john =
            $this->todayJohnUser();

        $johnId =
            (int) $john->id;

        $assignedIds = [];

        DB::transaction(
            function () use (
                $request,
                $actor,
                $john,
                $johnId,
                $period,
                &$assignedIds
            ): void {
                $rows =
                    $this
                        ->todayJohnCandidateQuery(
                            $johnId,
                            $period
                        )
                        ->lockForUpdate()
                        ->get();

                foreach ($rows as $lead) {
                    if (
                        ! $this->isOperationalLead(
                            $lead
                        )
                    ) {
                        continue;
                    }

                    $status =
                        strtolower(
                            trim(
                                (string) (
                                    $lead
                                        ->inquiry_status
                                    ?? ''
                                )
                            )
                        );

                    /*
                     * Do not steal active work already
                     * progressed by a salesperson.
                     */
                    if (
                        ! in_array(
                            $status,
                            [
                                '',
                                'new',
                                'pending',
                                'assigned',
                            ],
                            true
                        )
                    ) {
                        continue;
                    }

                    if (
                        (int) (
                            $lead
                                ->assigned_agent_id
                            ?? 0
                        ) === $johnId
                    ) {
                        continue;
                    }

                    $oldAgentId =
                        filled(
                            $lead
                                ->assigned_agent_id
                            ?? null
                        )
                            ? (int) $lead
                                ->assigned_agent_id
                            : null;

                    /*
                     * IMPORTANT:
                     * reuse normal CRM assignment service.
                     */
                    if (! $this->inquiries->assignUnassignedLeadToJohn(
                            (int) $lead->id,
                            $johnId,
                            (int) $actor->id
                        )) {
                            continue;
                        }

                    $now = now();

                    DB::table(
                        'audit_logs'
                    )->insert([
                        'user_id' =>
                            (int) $actor->id,

                        'action' =>
                            'inquiry.assignment.bulk_john',

                        'auditable_type' =>
                            'crm_leads',

                        'auditable_id' =>
                            (int) $lead->id,

                        'old_values' =>
                            json_encode([
                                'assigned_agent_id' =>
                                    $oldAgentId,

                                'inquiry_status' =>
                                    $lead
                                        ->inquiry_status
                                    ?? null,
                            ]),

                        'new_values' =>
                            json_encode([
                                'assigned_agent_id' =>
                                    $johnId,

                                'assigned_agent_name' =>
                                    (string) $john->name,

                                'bulk_today' => $period === 'today',
                                    'bulk_yesterday' => $period === 'yesterday',
                                    'bulk_backlog' => false,
                                    'assignment_period' => $period,
                            ]),

                        'ip_address' =>
                            $request->ip(),

                        'user_agent' =>
                            mb_substr(
                                (string)
                                $request->userAgent(),
                                0,
                                255
                            ),

                        'created_at' =>
                            $now,

                        'updated_at' =>
                            $now,
                    ]);

                    $assignedIds[] =
                        (int) $lead->id;
                }
            }
        );

        return response()->json([
            'success' => true,
            'period' => $period,

            'assigned_count' =>
                count($assignedIds),

            'assigned_ids' =>
                $assignedIds,

            ...$this->todayJohnSummary(
                $johnId,
                $period
            ),
        ]);
    }

    // JOHN_TODAY_YESTERDAY_V2
    private function todayJohnPeriod(Request $request): string
    {
        $period = $request->input('period', 'today');

        abort_unless(
            is_string($period)
            && in_array($period, ['today', 'yesterday'], true),
            422,
            'Only Today and Yesterday support auto-assignment.'
        );

        return $period;
    }

    private function authorizeTodayJohnBulk(
        Request $request
    ): void {
        $user =
            $request->user();

        abort_unless(
            $user
            && RbacService::can(
                $user->role,
                'inquiries',
                'update'
            ),
            403
        );

        $role =
            strtolower(
                trim(
                    str_replace(
                        '_',
                        ' ',
                        (string) (
                            $user->role
                            ?? ''
                        )
                    )
                )
            );

        /*
         * Button is a management shortcut.
         * Agents / Team Leads cannot self-trigger it.
         */
        abort_if(
            in_array(
                $role,
                [
                    'agent',
                    'team lead',
                ],
                true
            ),
            403
        );

        abort_unless(
            $this
                ->canAssignOperationalInquiries(
                    $request
                ),
            403,
            'You cannot assign inquiries.'
        );
    }

    private function todayJohnUser(): object
    {
        $query =
            DB::table('users')
                ->whereRaw(
                    "LOWER(TRIM(name)) = 'john'"
                )
                ->whereRaw(
                    "LOWER(TRIM(REPLACE("
                    ."role,"
                    ."'_',"
                    ."' '"
                    ."))) = 'team lead'"
                );

        if (
            Schema::hasColumn(
                'users',
                'is_active'
            )
        ) {
            $query->where(
                'is_active',
                true
            );
        }

        if (
            Schema::hasColumn(
                'users',
                'status'
            )
        ) {
            $query->where(
                function ($active): void {
                    $active
                        ->whereNull('status')
                        ->orWhereRaw(
                            "LOWER(TRIM(status)) "
                            ."NOT IN "
                            ."('inactive',"
                            ."'disabled',"
                            ."'deleted')"
                        );
                }
            );
        }

        $rows =
            $query
                ->orderBy('id')
                ->get([
                    'id',
                    'name',
                    'role',
                ]);

        abort_unless(
            $rows->count() === 1,
            422,
            'Active John Team Lead could not be uniquely identified.'
        );

        return $rows->first();
    }

    // JOHN_UNASSIGNED_BACKLOG_FIX_V1
    private function todayJohnBaseQuery(string $period)
    {
        abort_unless(
            in_array($period, ['today', 'yesterday'], true),
            422,
            'Invalid auto-assignment period.'
        );

        $today = now(
            (string) config('app.timezone', 'Europe/London')
        )->startOfDay();

        $start = $period === 'yesterday'
            ? $today->copy()->subDay()
            : $today->copy();

        $end = $start->copy()->addDay();

        $query = DB::table('crm_leads')
            ->whereRaw(
                'COALESCE(crm_leads.first_inquiry_at, crm_leads.created_at) >= ?',
                [$start->format('Y-m-d H:i:s')]
            )
            ->whereRaw(
                'COALESCE(crm_leads.first_inquiry_at, crm_leads.created_at) < ?',
                [$end->format('Y-m-d H:i:s')]
            );

        if (Schema::hasColumn('crm_leads', 'merged_into_lead_id')) {
            $query->whereNull('crm_leads.merged_into_lead_id');
        }

        if (Schema::hasColumn('crm_leads', 'booking_id')) {
            $query->whereNull('crm_leads.booking_id');
        }

        if (Schema::hasColumn('crm_leads', 'closed_at')) {
            $query->whereNull('crm_leads.closed_at');
        }

        if (Schema::hasTable('bookings')) {
            $query->whereNotExists(function ($bookings): void {
                $bookings->selectRaw('1')
                    ->from('bookings as john_booking_check')
                    ->whereColumn(
                        'john_booking_check.lead_id',
                        'crm_leads.id'
                    );
            });
        }

        return $query;
    }

    private function todayJohnCandidateQuery(int $johnId, string $period)
    {
        return $this->todayJohnBaseQuery($period)
            // Existing owners must never be overwritten.
            ->whereNull('crm_leads.assigned_agent_id')
            // Prior allocation or delegation requires manual review.
            ->whereNull('crm_leads.assigned_at')
            ->whereNull('crm_leads.assigned_by')
            ->whereNotExists(function ($history): void {
                $history->selectRaw('1')
                    ->from('audit_logs as john_assignment_history')
                    ->whereColumn(
                        'john_assignment_history.auditable_id',
                        'crm_leads.id'
                    )
                    ->where(
                        'john_assignment_history.auditable_type',
                        'crm_leads'
                    )
                    ->whereIn(
                        'john_assignment_history.action',
                        [
                            'inquiry.assignment.updated',
                            'inquiry.assignment.delegated',
                            'inquiry.assignment.bulk_john',
                        ]
                    );
            })
            ->where(function ($status): void {
                $status->whereNull('crm_leads.inquiry_status')
                    ->orWhereRaw(
                        "TRIM(COALESCE(crm_leads.inquiry_status, '')) = ''"
                    )
                    ->orWhereRaw(
                        "LOWER(TRIM(crm_leads.inquiry_status)) "
                        ."IN ('new', 'pending', 'assigned')"
                    );
            })
            ->whereNotExists(
                function ($linked) use ($johnId): void {
                    $linked->selectRaw('1')
                        ->from('whatsapp_conversations as john_wc')
                        ->where(function ($relationship): void {
                            $relationship
                                ->whereColumn(
                                    'john_wc.lead_id',
                                    'crm_leads.id'
                                )
                                ->orWhereColumn(
                                    'john_wc.id',
                                    'crm_leads.whatsapp_conversation_id'
                                );
                        })
                        ->whereNotNull('john_wc.assigned_to')
                        ->where('john_wc.assigned_to', '<>', $johnId);
                }
            )
            // JOHN_PHONE_OWNERSHIP_PREVIEW_V2
            // Exclude conversations already owned by other agents.
            ->whereNotExists(function ($unlinked) use ($johnId): void {
                $leadPhone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE("
                    ."crm_leads.phone, '+', ''), ' ', ''), '-', ''), "
                    ."'(', ''), ')', ''), '.', '')";

                $chatPhone = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE("
                    ."john_unlinked_wc.phone, '+', ''), ' ', ''), "
                    ."'-', ''), '(', ''), ')', ''), '.', '')";

                $unlinked->selectRaw('1')
                    ->from('whatsapp_conversations as john_unlinked_wc')
                    ->whereNull('john_unlinked_wc.lead_id')
                    ->whereNotNull('john_unlinked_wc.assigned_to')
                    ->where('john_unlinked_wc.assigned_to', '<>', $johnId)
                    ->whereRaw("{$leadPhone} <> ''")
                    ->whereRaw("{$chatPhone} = {$leadPhone}");
            });
    }

    private function todayJohnSummary(int $johnId, string $period): array
    {
        $total = (clone $this->todayJohnBaseQuery($period))->count();

        $today = $this->applyPeriod(
            $this->todayJohnBaseQuery('today'),
            'today'
        )->count();

        $alreadyJohn = (clone $this->todayJohnBaseQuery($period))
            ->where('crm_leads.assigned_agent_id', $johnId)
            ->count();

        $eligible = (clone $this->todayJohnCandidateQuery($johnId, $period))
            ->count();

        return [
            'total_today' => (int) $today,
            'total_in_scope' => (int) $total,
            'already_john_count' => (int) $alreadyJohn,
            'eligible_count' => (int) $eligible,
        ];
    }

    public function update(Request $request, int $lead): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'inquiries', 'update'), 403);
        $this->authorizeLead($request, $lead);
        $data = $request->validate([
            'assigned_agent_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'inquiry_status' => ['sometimes', Rule::in(['new', 'assigned', 'contacted', 'quoted', 'follow_up', 'converted', 'lost', 'draft'])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        // JOHN_LIMITED_DELEGATION_V1C
        if (
            array_key_exists(
                'assigned_agent_id',
                $data
            )
        ) {
            $actor = $request->user();

            $currentLead =
                DB::table('crm_leads')
                    ->where('id', $lead)
                    ->first();

            abort_unless(
                $actor && $currentLead,
                404
            );

            $isJohnDelegation =
                $this->isJohnDelegatedAssigner(
                    $request
                );

            abort_unless(
                $actor->canAssignInquiries()
                || $isJohnDelegation,
                403,
                'You cannot assign inquiries '
                .'to other agents.'
            );

            abort_unless(
                $this->isOperationalLead(
                    $currentLead
                ),
                403,
                'Historical leads cannot '
                .'be reassigned.'
            );

            if ($isJohnDelegation) {
                abort_unless(
                    (int) (
                        $currentLead
                            ->assigned_agent_id
                        ?? 0
                    ) === (int) $actor->id,
                    403,
                    'John can only delegate a lead '
                    .'currently assigned to John.'
                );

                $originalAssigner =
                    filled(
                        $currentLead->assigned_by
                        ?? null
                    )
                        ? DB::table('users')
                            ->where(
                                'id',
                                $currentLead
                                    ->assigned_by
                            )
                            ->first()
                        : null;

                $assignerRole = strtolower(
                    str_replace(
                        '_',
                        ' ',
                        trim(
                            (string) (
                                $originalAssigner
                                    ->role
                                ?? ''
                            )
                        )
                    )
                );

                abort_unless(
                    in_array(
                        $assignerRole,
                        [
                            'super admin',
                            'admin',
                        ],
                        true
                    ),
                    403,
                    'John can only delegate leads '
                    .'assigned by Super Admin '
                    .'or Admin.'
                );

                abort_if(
                    array_diff(
                        array_keys($data),
                        ['assigned_agent_id']
                    ) !== [],
                    422,
                    'John delegation may only '
                    .'change the assigned Agent.'
                );
            }

            $targetAgentId =
                filled(
                    $data['assigned_agent_id']
                    ?? null
                )
                    ? (int) $data[
                        'assigned_agent_id'
                    ]
                    : null;

            if ($isJohnDelegation) {
                abort_unless(
                    $targetAgentId,
                    422,
                    'Select an active Agent.'
                );

                abort_if(
                    $targetAgentId
                    === (int) $actor->id,
                    422,
                    'Select another active Agent.'
                );
            }

            $targetAgent = null;

            if ($targetAgentId) {
                $targetQuery =
                    DB::table('users')
                        ->where(
                            'id',
                            $targetAgentId
                        )
                        ;

                if ($isJohnDelegation) {
                    $targetQuery->whereRaw(
                        "LOWER(TRIM(role)) = 'agent'"
                    );
                } else {
                    $targetQuery->whereRaw(
                        "LOWER(TRIM(REPLACE(role, '_', ' '))) IN ('agent', 'team lead')"
                    );
                }

                if (
                    Schema::hasColumn(
                        'users',
                        'is_active'
                    )
                ) {
                    $targetQuery->where(
                        'is_active',
                        true
                    );
                }

                if (
                    Schema::hasColumn(
                        'users',
                        'status'
                    )
                ) {
                    $targetQuery->where(
                        function ($active): void {
                            $active
                                ->whereNull('status')
                                ->orWhereRaw(
                                    "LOWER(TRIM(status)) "
                                    ."NOT IN "
                                    ."('inactive',"
                                    ."'disabled',"
                                    ."'deleted')"
                                );
                        }
                    );
                }

                $targetAgent =
                    $targetQuery->first();

                abort_unless(
                    $targetAgent,
                    422,
                    'The selected user is not '
                    .'an active Agent.'
                );
            }

            $oldAgentId =
                filled(
                    $currentLead
                        ->assigned_agent_id
                    ?? null
                )
                    ? (int) $currentLead
                        ->assigned_agent_id
                    : null;

            DB::transaction(
                function () use (
                    $lead,
                    $targetAgentId,
                    $targetAgent,
                    $oldAgentId,
                    $actor,
                    $request,
                    $isJohnDelegation
                ): void {
                    $this->inquiries
                        ->assignLead(
                            $lead,
                            $targetAgentId,
                            $actor->id
                        );

                    $now = now();

                    DB::table('audit_logs')
                        ->insert([
                            'user_id' =>
                                $actor->id,

                            'action' =>
                                $isJohnDelegation
                                    ? 'inquiry.assignment.delegated'
                                    : 'inquiry.assignment.updated',

                            'auditable_type' =>
                                'crm_leads',

                            'auditable_id' =>
                                $lead,

                            'old_values' =>
                                json_encode([
                                    'assigned_agent_id' =>
                                        $oldAgentId,
                                ]),

                            'new_values' =>
                                json_encode([
                                    'assigned_agent_id' =>
                                        $targetAgentId,

                                    'assigned_agent_name' =>
                                        $targetAgent?->name,

                                    'delegated_by_john' =>
                                        $isJohnDelegation,
                                ]),

                            'ip_address' =>
                                $request->ip(),

                            'user_agent' =>
                                mb_substr(
                                    (string)
                                    $request->userAgent(),
                                    0,
                                    255
                                ),

                            'created_at' =>
                                $now,

                            'updated_at' =>
                                $now,
                        ]);
                }
            );

            unset(
                $data['assigned_agent_id']
            );
        }
        $note = trim((string) ($data['note'] ?? ''));
        unset($data['note']);
        if ($data !== []) {
            $data['handled_by'] = $request->user()->id;
            $data['last_handled_at'] = now();
            $data['updated_at'] = now();
            DB::table('crm_leads')->where('id', $lead)->update($data);
        }
        if ($note !== '') {
            $this->inquiries->addNote($lead, $request->user()->id, $note, array_key_exists('inquiry_status', $data) ? 'status_change' : 'note');
        }

        return response()->json(DB::table('crm_leads')->find($lead));
    }

    public function followUp(Request $request, int $lead): JsonResponse
    {
        $this->authorizeLead($request, $lead);
        $record = DB::table('crm_leads')->find($lead);
        abort_unless($record, 404);
        DB::table('crm_leads')->where('id', $lead)->update(['inquiry_status' => 'follow_up', 'handled_by' => $request->user()->id, 'last_handled_at' => now(), 'updated_at' => now()]);
        DB::table('crm_tasks')->insert([
            'title' => 'Follow up: '.$record->name, 'related_to' => 'Inquiry #'.$lead, 'priority' => 'Medium',
            'due_date' => now()->addDay()->toDateString(), 'assignee' => $request->user()->name,
            'status' => 'Open', 'lead_id' => $lead,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Follow-up task created.']);
    }

    public function note(Request $request, int $lead): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'inquiries', 'update'), 403);
        $this->authorizeLead($request, $lead);
        $data = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
        ]);

        $this->inquiries->addNote($lead, $request->user()->id, $data['note']);

        return response()->json(DB::table('crm_leads')->find($lead));
    }

    public function close(Request $request, int $lead): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'inquiries', 'update'), 403);
        $this->authorizeLead($request, $lead);
        $data = $request->validate([
            'close_status' => ['required', Rule::in(self::CLOSE_STATUSES)],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $this->inquiries->closeLead($lead, $request->user()->id, $data['close_status'], $data['reason']);

        return response()->json(DB::table('crm_leads')->find($lead));
    }

    // FOLLOWUP_COMMAND_SCOPE_V2
    public function followUps(
        Request $request
    ): JsonResponse {
        abort_unless(
            RbacService::can(
                $request->user()?->role,
                'inquiries',
                'read'
            ),
            403
        );

        $canManage =
            $this->canManageFollowups(
                $request
            );

        $requestedPeriod = trim(
            $request
                ->string('period')
                ->toString()
        );

        $period = in_array(
            $requestedPeriod,
            [
                'today',
                'yesterday',
                'last_7_days',
                'older',
                'all',
            ],
            true
        )
            ? $requestedPeriod
            : 'today';

        $status = trim(
            $request
                ->string('status')
                ->toString()
        );

        // The normal Lead Control date filter uses
        // inquiry date. Follow-up reporting must use
        // assignment date instead.
        $filters = $this->leadFilters(
            $request,
            'all'
        );

        // FOLLOWUPS_CURRENT_WHATSAPP_ONLY_V1
        // Only current live WhatsApp activity is
        // allowed in this operational view.
        $filters[
            'current_live_whatsapp_only'
        ] = true;

        // FOLLOWUP_EXCLUDE_HISTORY_ONLY_V1
        // Imported archive-only WhatsApp
        // conversations are not operational
        // follow-up records.
        $filters[
            'exclude_history_only_whatsapp'
        ] = true;

        $dateFrom =
            $filters['date_from'] ?? null;

        $dateTo =
            $filters['date_to'] ?? null;

        $filters['period'] = 'all';
        $filters['status'] = null;
        $filters['date_from'] = null;
        $filters['date_to'] = null;

        $viewerId = $canManage
            ? null
            : $request->user()?->id;

        $scoped = $this
            ->leadControlStats
            ->baseQuery(
                $filters,
                $viewerId,
                $canManage
            );

        // LEAD_OPERATIONAL_CUTOFF_V1C_FOLLOWUPS
        // ZOYA_VERIFIED_LEAD_EXCEPTION_V2_FOLLOWUPS
        $scoped->where(function ($operationalLead): void {
            $operationalLead
                ->whereRaw(
                    'COALESCE('
                    .'crm_leads.first_inquiry_at, '
                    .'crm_leads.created_at'
                    .') >= ?',
                    ['2026-07-28 00:00:00']
                )
                ->orWhere('crm_leads.id', 3898);
        });

        $assignmentDateExpression =
            'COALESCE('
            .'crm_leads.assigned_at, '
            .'crm_leads.created_at'
            .')';

        $timezone = (string) config(
            'app.timezone',
            'Europe/London'
        );

        $now = now($timezone);

        $today = $now
            ->copy()
            ->startOfDay();

        $tomorrow = $today
            ->copy()
            ->addDay();

        if (filled($dateFrom)) {
            $scoped->whereRaw(
                "DATE("
                .$assignmentDateExpression
                .") >= ?",
                [(string) $dateFrom]
            );
        }

        if (filled($dateTo)) {
            $scoped->whereRaw(
                "DATE("
                .$assignmentDateExpression
                .") <= ?",
                [(string) $dateTo]
            );
        }

        if (
            ! filled($dateFrom)
            && ! filled($dateTo)
        ) {
            match ($period) {
                'today' =>
                    $scoped->whereRaw(
                        $assignmentDateExpression
                        .' >= ? AND '
                        .$assignmentDateExpression
                        .' < ?',
                        [
                            $today,
                            $tomorrow,
                        ]
                    ),

                'yesterday' =>
                    $scoped->whereRaw(
                        $assignmentDateExpression
                        .' >= ? AND '
                        .$assignmentDateExpression
                        .' < ?',
                        [
                            $today
                                ->copy()
                                ->subDay(),

                            $today,
                        ]
                    ),

                'last_7_days' =>
                    $scoped->whereRaw(
                        $assignmentDateExpression
                        .' >= ? AND '
                        .$assignmentDateExpression
                        .' < ?',
                        [
                            $today
                                ->copy()
                                ->subDays(6),

                            $tomorrow,
                        ]
                    ),

                'older' =>
                    $scoped->whereRaw(
                        $assignmentDateExpression
                        .' < ?',
                        [
                            $today
                                ->copy()
                                ->subDays(6),
                        ]
                    ),

                default => null,
            };
        }

        $assignedBase =
            (clone $scoped)
                ->whereNotNull(
                    'crm_leads.assigned_agent_id'
                );

        // Cards and table now use the same
        // assigned and date-filtered population.
        $stats = $this
            ->leadControlStats
            ->followUpStats(
                clone $assignedBase
            );

        $base = (clone $assignedBase)
            ->leftJoin(
                'users as assigned',
                'assigned.id',
                '=',
                'crm_leads.assigned_agent_id'
            )
            ->leftJoin(
                'users as handled',
                'handled.id',
                '=',
                'crm_leads.handled_by'
            )
            ->leftJoin(
                'bookings',
                'bookings.id',
                '=',
                'crm_leads.booking_id'
            )
            ->select(
                'crm_leads.*',
                'assigned.name as assigned_agent_name',
                'handled.name as handled_by_name',
                'bookings.booking_no',
                'bookings.status as booking_status'
            );

        $query = clone $base;

        match ($status) {
            'pending' =>
                $query->where(
                    'crm_leads.follow_up_status',
                    'pending'
                ),

            'contacted' =>
                $query->where(
                    'crm_leads.follow_up_status',
                    'contacted'
                ),

            'waiting_customer' =>
                $query
                    ->whereNotNull(
                        'crm_leads.last_agent_message_at'
                    )
                    ->where(
                        function ($sub): void {
                            $sub
                                ->whereNull(
                                    'crm_leads.last_customer_message_at'
                                )
                                ->orWhereColumn(
                                    'crm_leads.last_agent_message_at',
                                    '>=',
                                    'crm_leads.last_customer_message_at'
                                );
                        }
                    ),

            'customer_replied',
            'agent_reply_pending' =>
                $query
                    ->whereNotNull(
                        'crm_leads.last_customer_message_at'
                    )
                    ->where(
                        function ($sub): void {
                            $sub
                                ->whereNull(
                                    'crm_leads.last_agent_message_at'
                                )
                                ->orWhereColumn(
                                    'crm_leads.last_customer_message_at',
                                    '>',
                                    'crm_leads.last_agent_message_at'
                                );
                        }
                    ),

            'overdue' =>
                $query
                    ->whereNotNull(
                        'crm_leads.follow_up_due_at'
                    )
                    ->where(
                        'crm_leads.follow_up_due_at',
                        '<',
                        $now
                    ),

            'converted' =>
                $query->where(
                    function ($sub): void {
                        $sub
                            ->whereNotNull(
                                'crm_leads.booking_id'
                            )
                            ->orWhere(
                                'crm_leads.inquiry_status',
                                'converted'
                            )
                            ->orWhere(
                                'crm_leads.close_status',
                                'converted'
                            )
                            ->orWhere(
                                'crm_leads.stage',
                                'converted'
                            );
                    }
                ),

            'closed' =>
                $query->where(
                    function ($sub): void {
                        $sub
                            ->whereIn(
                                'crm_leads.close_status',
                                [
                                    'lost',
                                    'not_interested',
                                    'not_qualified',
                                    'draft',
                                    'archived',
                                    'closed',
                                ]
                            )
                            ->orWhereIn(
                                'crm_leads.inquiry_status',
                                [
                                    'lost',
                                    'not_interested',
                                    'not_qualified',
                                    'draft',
                                    'closed',
                                ]
                            );
                    }
                ),

            'done_today' =>
                $query->where(
                    function ($sub) use (
                        $today,
                        $tomorrow
                    ): void {
                        $sub
                            ->whereBetween(
                                'crm_leads.last_handled_at',
                                [
                                    $today,
                                    $tomorrow,
                                ]
                            )
                            ->orWhereBetween(
                                'crm_leads.last_agent_message_at',
                                [
                                    $today,
                                    $tomorrow,
                                ]
                            )
                            ->orWhereBetween(
                                'crm_leads.closed_at',
                                [
                                    $today,
                                    $tomorrow,
                                ]
                            );
                    }
                ),

            default => null,
        };

        $leads = $query
            ->orderByRaw(
                "CASE "
                ."WHEN crm_leads.follow_up_status = 'overdue' THEN 0 "
                ."WHEN crm_leads.follow_up_status = 'agent_reply_pending' THEN 1 "
                ."WHEN crm_leads.follow_up_status = 'pending' THEN 2 "
                ."ELSE 3 END"
            )
            ->orderByRaw(
                'COALESCE('
                .'crm_leads.follow_up_due_at, '
                .'crm_leads.last_message_at, '
                .'crm_leads.updated_at'
                .') ASC'
            )
            ->limit(500)
            ->get();

        return response()->json([
            'leads' => $leads,

            'stats' => $stats,

            'agents' =>
                $canManage
                    ? DB::table('users')
                        ->where(
                            'role',
                            'Agent'
                        )
                        ->when(
                            Schema::hasColumn(
                                'users',
                                'is_active'
                            ),
                            fn ($agentQuery) =>
                                $agentQuery->where(
                                    'is_active',
                                    true
                                )
                        )
                        ->orderBy('name')
                        ->get([
                            'id',
                            'name',
                        ])
                    : [],

            'period' => $period,

            'can_manage_followups' =>
                $canManage,

            'scope' =>
                'assigned_leads_only',

            'reporting_timezone' =>
                $timezone,
        ]);
    }

    public function convert(Request $request, int $lead): JsonResponse
    {
        $this->authorizeLead($request, $lead);
        $record = DB::table('crm_leads')->find($lead);
        abort_unless($record, 404);
        if ($record->booking_id) {
            DB::table('crm_leads')->where('id', $lead)->update(['inquiry_status' => 'converted', 'updated_at' => now()]);
        }

        return response()->json(['lead' => $record, 'booking_created' => (bool) $record->booking_id]);
    }

    public function import(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()?->role, ['Super Admin', 'Admin', 'Manager'], true), 403);
        $data = $request->validate(['source' => ['required', Rule::in(['google_sheet', 'meta_lead_form', 'meta_ads'])], 'rows' => ['required', 'array', 'max:1000'], 'rows.*' => ['array']]);
        $created = $updated = 0;
        foreach ($data['rows'] as $row) {
            $result = $this->inquiries->import($row, $data['source']);
            $result['created'] ? $created++ : $updated++;
        }

        return response()->json(compact('created', 'updated'));
    }

    // LEAD_OPERATIONAL_CUTOFF_V1C
    private function isOperationalLead(
        object $lead
    ): bool {
        // ZOYA_VERIFIED_LEAD_EXCEPTION_V2_METHOD
        if ((int) ($lead->id ?? 0) === 3898) {
            return true;
        }

        $receivedAt =
            $lead->first_inquiry_at
            ?? $lead->created_at
            ?? null;

        if (! $receivedAt) {
            return false;
        }

        try {
            return \Carbon\CarbonImmutable::parse(
                $receivedAt,
                config(
                    'app.timezone',
                    'Europe/London'
                )
            )->greaterThanOrEqualTo(
                \Carbon\CarbonImmutable::create(
                    2026,
                    7,
                    28,
                    0,
                    0,
                    0,
                    config(
                        'app.timezone',
                        'Europe/London'
                    )
                )
            );
        } catch (\Throwable) {
            return false;
        }
    }

    private function isJohnDelegatedAssigner(
        Request $request
    ): bool {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        $status = strtolower(
            trim(
                (string) (
                    $user->status
                    ?? 'active'
                )
            )
        );

        return
            (int) $user->id === 3
            && strtolower(
                trim((string) $user->name)
            ) === 'john'
            && in_array(
                strtolower(
                    trim(
                        str_replace(
                            '_',
                            ' ',
                            (string) $user->role
                        )
                    )
                ),
                ['agent', 'team lead'],
                true
            )
            && ! in_array(
                $status,
                [
                    'inactive',
                    'disabled',
                    'deleted',
                ],
                true
            );
    }

    private function canAssignOperationalInquiries(
        Request $request
    ): bool {
        return
            (bool) $request
                ->user()
                ?->canAssignInquiries()
            || $this
                ->isJohnDelegatedAssigner(
                    $request
                );
    }

    private function activeInquiryAgents(
        Request $request
    ) {
        if (
            ! $this->canAssignOperationalInquiries(
                $request
            )
        ) {
            return collect();
        }

        $query =
            DB::table('users');

        if ($this->isJohnDelegatedAssigner($request)) {
            $query->whereRaw(
                "LOWER(TRIM(role)) = 'agent'"
            );
        } else {
            $query->whereRaw(
                "LOWER(TRIM(REPLACE(role, '_', ' '))) IN ('agent', 'team lead')"
            );
        }

        if (
            Schema::hasColumn(
                'users',
                'is_active'
            )
        ) {
            $query->where(
                'is_active',
                true
            );
        }

        if (
            Schema::hasColumn(
                'users',
                'status'
            )
        ) {
            $query->where(
                function ($active): void {
                    $active
                        ->whereNull('status')
                        ->orWhereRaw(
                            "LOWER(TRIM(status)) "
                            ."NOT IN "
                            ."('inactive',"
                            ."'disabled',"
                            ."'deleted')"
                        );
                }
            );
        }

        return $query
            ->orderBy('name')
            ->get([
                'id',
                'name',
            ]);
    }

    private function scope(Request $request)
    {
        $query = DB::table('crm_leads');

        // LEAD_OPERATIONAL_CUTOFF_V1C_SCOPE
        // ZOYA_VERIFIED_LEAD_EXCEPTION_V2_SCOPE
        $query->where(function ($operationalLead): void {
            $operationalLead
                ->whereRaw(
                    'COALESCE('
                    .'crm_leads.first_inquiry_at, '
                    .'crm_leads.created_at'
                    .') >= ?',
                    ['2026-07-28 00:00:00']
                )
                ->orWhere('crm_leads.id', 3898);
        });
        if (! $request->user()?->canViewAllInquiries()) {
            $user = $request->user();
            $query->where('assigned_agent_id', $user->id);
        }

        return $query;
    }

    private function canManageFollowups(Request $request): bool
    {
        // FINANCE_INQUIRY_ACCESS_V1
        $user = $request->user();

        return (bool) ($user && (in_array($user->role, ['Super Admin', 'super_admin'], true) || $user->isInquiryManager() || $user->isFinance()));
    }

    private function leadFilters(Request $request, string $period): array
    {
        return [
            'period' => $period,
            'source' => $request->string('source')->toString() ?: 'all_combined',
            'status' => $request->string('status')->toString(),
            'agent_id' => $request->input('agent_id'),
            'date_from' => $request->input('date_from'),
            'date_to' => $request->input('date_to'),
            'q' => $request->string('q')->toString(),
        ];
    }

    private function applyPeriod($query, string $period)
    {
        $today = now()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $dateExpression = 'COALESCE(crm_leads.first_inquiry_at, crm_leads.created_at)';

        return match ($period) {
            'yesterday' => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today->copy()->subDay(), $today]),
            'last_7_days' => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today->copy()->subDays(6), $tomorrow]),
            'older' => $query->whereRaw("{$dateExpression} < ?", [$today->copy()->subDays(6)]),
            'all' => $query,
            default => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today, $tomorrow]),
        };
    }

    private function applySourceFilter($query, string $source)
    {
        return match ($source) {
            'whatsapp_group' => $query->whereIn('crm_leads.source', ['whatsapp', 'whatsapp_campaign_response']),
            'meta_ads' => $query->where('crm_leads.source', 'meta_ads'),
            'legacy_archive' => $query->whereNotIn('crm_leads.source', ['whatsapp', 'whatsapp_campaign_response', 'meta_ads']),
            'all_separated' => $query->whereIn('crm_leads.source', ['whatsapp', 'whatsapp_campaign_response', 'meta_ads']),
            'all_combined' => $query,
            default => $query->where('crm_leads.source', $source),
        };
    }

    private function applyFollowUpPeriod($query, string $period)
    {
        $today = now()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $dateExpression = 'COALESCE(crm_leads.assigned_at, crm_leads.created_at)';

        return match ($period) {
            'today' => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today, $tomorrow]),
            'yesterday' => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today->copy()->subDay(), $today]),
            'last_7_days' => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today->copy()->subDays(6), $tomorrow]),
            'older' => $query->whereRaw("{$dateExpression} < ?", [$today->copy()->subDays(6)]),
            default => $query,
        };
    }

    private function authorizeLead(Request $request, int $lead): void
    {
        abort_unless(RbacService::can($request->user()?->role, 'inquiries', 'update'), 403);
        if (! $request->user()?->canViewAllInquiries()) {
            $user = $request->user();
            abort_unless(DB::table('crm_leads')->where('id', $lead)
                ->where('assigned_agent_id', $user->id)
                ->exists(), 403);
        }
    }

    private function hydrateLatestWhatsappMessages($leads): void
    {
        $conversationIds = $leads->pluck('whatsapp_conversation_id')->filter()->unique()->values();
        $phones = $leads->pluck('normalized_phone')->merge($leads->pluck('phone'))
            ->map(fn ($phone) => preg_replace('/\D+/', '', (string) $phone))
            ->filter()->unique()->values();

        if ($conversationIds->isEmpty() && $phones->isEmpty()) {
            return;
        }

        $orderColumns = collect([
            'canonical_order_at',
            'whatsapp_timestamp',
            'sent_at',
            'created_at',
        ])->filter(fn (string $column): bool => Schema::hasColumn('whatsapp_messages', $column))
            ->map(fn (string $column): string => 'messages.'.$column)
            ->values();

        $orderExpression = $orderColumns->isNotEmpty()
            ? 'COALESCE('.$orderColumns->implode(', ').')'
            : 'messages.id';

        $messages = DB::table('whatsapp_messages as messages')
            ->leftJoin(
                'users as message_authors',
                'message_authors.id',
                '=',
                'messages.created_by'
            )
            ->where('messages.message_type', 'whatsapp')
            ->whereRaw(
                "JSON_UNQUOTE(
                    JSON_EXTRACT(messages.payload, '$.provider')
                ) = ?",
                ['telnyx']
            )
            ->where(function ($query) use ($conversationIds, $phones): void {
                if ($conversationIds->isNotEmpty()) {
                    $query->whereIn('messages.conversation_id', $conversationIds);
                }

                if ($phones->isNotEmpty()) {
                    $method = $conversationIds->isNotEmpty() ? 'orWhereRaw' : 'whereRaw';
                    $placeholders = $phones->map(fn () => '?')->implode(',');

                    $query->{$method}(
                        "REPLACE(REPLACE(REPLACE(REPLACE(messages.customer_number, '+', ''), ' ', ''), '-', ''), '(', '') IN ({$placeholders})",
                        $phones->all(),
                    );
                }
            })
            ->select('messages.*', 'message_authors.name as created_by_name')
            ->orderByRaw($orderExpression.' DESC')
            ->orderByDesc('messages.id')
            ->get();

        $byConversation = $messages
            ->filter(fn ($message) => filled($message->conversation_id))
            ->unique('conversation_id')
            ->keyBy('conversation_id');

        $byPhone = $messages
            ->filter(fn ($message) => filled($message->customer_number))
            ->unique(fn ($message) => preg_replace('/\D+/', '', (string) $message->customer_number))
            ->keyBy(fn ($message) => preg_replace('/\D+/', '', (string) $message->customer_number));

        foreach ($leads as $lead) {
            $phone = preg_replace('/\D+/', '', (string) ($lead->normalized_phone ?: $lead->phone));
            $message = $byConversation->get($lead->whatsapp_conversation_id) ?: $byPhone->get($phone);

            if (! $message) {
                continue;
            }

            $direction = strtolower(trim((string) ($message->direction ?? 'inbound')));
            $isOutbound = str_starts_with($direction, 'outbound')
                || in_array($direction, ['sent', 'agent', 'team'], true);

            $resolvedText = $this->messageTextResolver->resolve(
                $this->decodeWhatsappPayload($message->payload ?? null),
                $message->body ?? $lead->latest_message,
                $message->caption ?? null,
                $message->message_type ?? null,
            );

            $senderName = trim((string) (
                $message->sent_by_name
                ?: $message->created_by_name
                ?: ''
            ));

            if ($isOutbound) {
                $senderLabel = match (strtolower($senderName)) {
                    'whatsapp business app' => 'WhatsApp Business App reply',
                    '' => 'Team reply',
                    default => $senderName.' replied',
                };
            } else {
                $senderLabel = 'Customer message';
            }

            $lead->latest_message = $resolvedText;
            $lead->latest_message_direction = $isOutbound ? 'outbound' : 'inbound';
            $lead->latest_message_sender = $senderName ?: ($isOutbound ? 'Team' : ($lead->name ?: 'Customer'));
            $lead->latest_message_label = $senderLabel;
            $lead->latest_message_time = $message->canonical_order_at
                ?? $message->whatsapp_timestamp
                ?? $message->sent_at
                ?? $message->created_at
                ?? null;
        }
    }

    private function activityDateExpression(): string
    {
        return 'COALESCE(crm_leads.last_message_at, crm_leads.last_handled_at, crm_leads.updated_at, crm_leads.first_inquiry_at, crm_leads.created_at)';
    }

    private function groupAgentLeads($leads): array
    {
        $today = now()->startOfDay();
        $yesterday = $today->copy()->subDay();

        $groups = [
            'today' => ['label' => 'Today', 'count' => 0, 'leads' => []],
            'yesterday' => ['label' => 'Yesterday', 'count' => 0, 'leads' => []],
            'older' => ['label' => 'Older', 'count' => 0, 'leads' => []],
        ];

        foreach ($leads as $lead) {
            $activity = $lead->last_message_at ?: $lead->last_handled_at ?: $lead->updated_at ?: $lead->first_inquiry_at ?: $lead->created_at;
            $time = $activity ? Carbon::parse($activity) : null;
            $key = 'older';

            if ($time && $time->greaterThanOrEqualTo($today)) {
                $key = 'today';
            } elseif ($time && $time->greaterThanOrEqualTo($yesterday) && $time->lessThan($today)) {
                $key = 'yesterday';
            }

            $groups[$key]['count']++;
            $groups[$key]['leads'][] = $lead;
        }

        return $groups;
    }

    private function decodeWhatsappPayload(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }
        $decoded = json_decode((string) $payload, true);
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
