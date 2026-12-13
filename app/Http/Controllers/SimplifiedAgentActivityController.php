<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SimplifiedAgentActivityController extends Controller
{
    public function __construct(private AgentActivityController $activity) {}

    public function summary(Request $request): JsonResponse
    {
        $response = $this->activity->summary($request);
        $payload = $response->getData(true);
        $activeIds = $this->activeAgentIds();
        $periodKpis = $this->periodKpis($activeIds, $request);

        $agents = collect($payload['agents'] ?? [])
            ->filter(fn (array $agent): bool => $activeIds->contains((int) ($agent['agent_id'] ?? 0)))
            ->map(function (array $agent) use ($periodKpis): array {
                $agentId = (int) ($agent['agent_id'] ?? 0);
                $period = $periodKpis->get($agentId, []);

                // AGENT_ACTIVITY_PERIOD_KPI_RISK_PRESERVATION_V1
                //
                // periodKpis provides additional sales,
                // channel, call and financial statistics.
                // It must not replace the operational risk
                // values calculated by AgentActivityController.
                unset(
                    $period['customer_waiting'],
                    $period['untouched'],
                    $period['untouched_over_60_minutes'],
                    $period['overdue'],
                    $period['stale'],
                    $period['high_risk']
                );

                return array_replace($agent, $period);
            })
            ->values();

        $totals = $this->totals($agents, $payload['totals'] ?? []);
        $payload['agents'] = $agents->all();
        $payload['totals'] = $totals;
        $payload['owner_brief'] = [
            'online_agents' => $totals['online_agents'],
            'customer_waiting' => $totals['customer_waiting'],
            'untouched_over_60_minutes' => $totals['untouched_over_60_minutes'],
            'overdue' => $totals['overdue'],
            'recommended_focus' => $this->recommendedFocus($totals),
        ];
        $payload['ui'] = [
            'default_mode' => 'simple',
            'refresh_interval_seconds' => 30,
            'primary_cards' => ['online_agents', 'customer_waiting', 'untouched_over_60_minutes', 'overdue'],
            'priority_order' => ['customer_waiting', 'untouched', 'overdue', 'stale'],
            'advanced_analytics_collapsed' => true,
            'complete_agent_kpis' => true,
        ];
        $payload['kpi_coverage'] = [
            'communication_source' => 'lead_communication_activities excluding simulated records',
            'call_source' => 'telnyx_call_sessions',
            'sales_source' => 'crm_leads, bookings, payments and payment_link_requests',
            'airline_quote_agent_attribution' => false,
            'tasks_tracking_available' => Schema::hasTable('tasks') || Schema::hasTable('crm_tasks'),
            'notes' => [
                'Operational channel counts use activity dates inside the selected period.',
                'Telnyx calls are attributed by telnyx_call_sessions.agent_id.',
                'Quoted leads use assigned lead stage because airline_quotes has no agent field.',
                'Simulated Twilio test events are excluded from production KPIs.',
            ],
        ];

        return response()->json($payload, $response->getStatusCode());
    }

    public function agent(
        Request $request,
        int $agent
    ): JsonResponse {
        abort_unless(
            $this->activeAgentIds()
                ->contains($agent),
            404,
            'Active agent not found.'
        );

        // AGENT_DETAIL_EFFECTIVE_PERIOD_V2
        //
        // The operational CRM reporting period begins
        // on 28 July 2026. An explicitly selected later
        // date remains valid.
        $timezone = (string) config(
            'app.timezone',
            'Europe/London'
        );

        $operationalStart =
            \Carbon\CarbonImmutable::create(
                2026,
                7,
                28,
                0,
                0,
                0,
                $timezone
            );

        try {
            $requestedStart =
                filled(
                    $request->query('date_from')
                )
                    ? \Carbon\CarbonImmutable::parse(
                        (string) $request->query(
                            'date_from'
                        ),
                        $timezone
                    )->startOfDay()
                    : $operationalStart;
        } catch (\Throwable) {
            $requestedStart =
                $operationalStart;
        }

        $effectiveStart =
            $requestedStart->greaterThan(
                $operationalStart
            )
                ? $requestedStart
                : $operationalStart;

        try {
            $requestedEnd =
                filled(
                    $request->query('date_to')
                )
                    ? \Carbon\CarbonImmutable::parse(
                        (string) $request->query(
                            'date_to'
                        ),
                        $timezone
                    )->endOfDay()
                    : \Carbon\CarbonImmutable::now(
                        $timezone
                    )->endOfDay();
        } catch (\Throwable) {
            $requestedEnd =
                \Carbon\CarbonImmutable::now(
                    $timezone
                )->endOfDay();
        }

        $effectiveEnd =
            $requestedEnd->lessThan(
                $effectiveStart
            )
                ? $effectiveStart->endOfDay()
                : $requestedEnd;

        $effectiveDateFrom =
            $effectiveStart->toDateString();

        $effectiveDateTo =
            $effectiveEnd->toDateString();

        $operationalRequest =
            clone $request;

        $operationalRequest->query->set(
            'date_from',
            $effectiveDateFrom
        );

        $operationalRequest->query->set(
            'date_to',
            $effectiveDateTo
        );

        // AGENT_DETAIL_DIRECT_OPERATIONAL_TRUTH_V2
        //
        // AgentActivityController already applies:
        // - the verified 28 July operational scope
        // - the Zoya lead 3898 exception
        // - closed/lost/converted risk exclusions
        //
        // Its lead list and overlapping SLA values are
        // therefore the final authority.
        $response =
            $this->activity->agent(
                $operationalRequest,
                $agent
            );

        $payload =
            $response->getData(true);

        $operationalSummary =
            $payload['summary']
            ?? [];

        $periodKpis =
            $this->periodKpis(
                collect([$agent]),
                $operationalRequest
            )->get(
                $agent,
                []
            );

        // Keep period-only booking, payment and detailed
        // communication fields. For every overlapping
        // value, direct operational data wins.
        $combinedSummary =
            array_replace(
                $periodKpis,
                $operationalSummary
            );

        $payload['summary'] =
            $combinedSummary;

        $payload['operational_kpis'] =
            $combinedSummary;

        $payload['totals'] =
            $combinedSummary;

        $payload['leads'] =
            array_values(
                $payload['leads']
                ?? []
            );

        $payload['meta'] =
            $payload['meta']
            ?? [
                'page' => 1,
                'per_page' => 25,
                'total' => count(
                    $payload['leads']
                ),
                'last_page' => 1,
                'priority' =>
                    $operationalRequest->query(
                        'priority',
                        'needs_attention'
                    ),
            ];

        $payload['priority_counts'] = [
            'all' =>
                (int) (
                    $combinedSummary[
                        'assigned'
                    ]
                    ?? 0
                ),

            'customer_waiting' =>
                (int) (
                    $combinedSummary[
                        'customer_waiting'
                    ]
                    ?? 0
                ),

            'untouched' =>
                (int) (
                    $combinedSummary[
                        'untouched'
                    ]
                    ?? 0
                ),

            'overdue' =>
                (int) (
                    $combinedSummary[
                        'overdue'
                    ]
                    ?? 0
                ),

            'needs_attention' =>
                (int) (
                    $combinedSummary[
                        'high_risk'
                    ]
                    ?? 0
                ),
        ];

        $insights = [];

        if (
            (
                $combinedSummary[
                    'customer_waiting'
                ]
                ?? 0
            ) > 0
        ) {
            $insights[] = [
                'type' => 'warning',
                'text' =>
                    (
                        $combinedSummary[
                            'customer_waiting'
                        ]
                        ?? 0
                    )
                    .' operational customers are '
                    .'waiting for a reply.',
            ];
        }

        if (
            (
                $combinedSummary[
                    'untouched_over_60_minutes'
                ]
                ?? 0
            ) > 0
        ) {
            $insights[] = [
                'type' => 'danger',
                'text' =>
                    (
                        $combinedSummary[
                            'untouched_over_60_minutes'
                        ]
                        ?? 0
                    )
                    .' operational leads have no '
                    .'tracked outbound after 60 minutes.',
            ];
        }

        if (
            (
                $combinedSummary['overdue']
                ?? 0
            ) > 0
        ) {
            $insights[] = [
                'type' => 'warning',
                'text' =>
                    (
                        $combinedSummary[
                            'overdue'
                        ]
                        ?? 0
                    )
                    .' operational follow-ups '
                    .'are overdue.',
            ];
        }

        if ($insights === []) {
            $insights[] = [
                'type' => 'good',
                'text' =>
                    'No operational accountability '
                    .'risks were detected for this agent.',
            ];
        }

        $payload['insights'] =
            $insights;

        $payload['alert_strip'] = [
            [
                'key' =>
                    'customer_waiting',

                'label' =>
                    'Customers Waiting',

                'count' =>
                    (int) (
                        $combinedSummary[
                            'customer_waiting'
                        ]
                        ?? 0
                    ),
            ],
            [
                'key' =>
                    'untouched',

                'label' =>
                    'Untouched Leads',

                'count' =>
                    (int) (
                        $combinedSummary[
                            'untouched'
                        ]
                        ?? 0
                    ),
            ],
            [
                'key' =>
                    'overdue',

                'label' =>
                    'Follow-ups Overdue',

                'count' =>
                    (int) (
                        $combinedSummary[
                            'overdue'
                        ]
                        ?? 0
                    ),
            ],
            [
                'key' =>
                    'needs_attention',

                'label' =>
                    'High-Risk Leads',

                'count' =>
                    (int) (
                        $combinedSummary[
                            'high_risk'
                        ]
                        ?? 0
                    ),
            ],
        ];

        $payload['coverage'] =
            array_replace(
                $payload['coverage']
                ?? [],
                [
                    'selected_agent_id' =>
                        $agent,

                    'selected_period_from' =>
                        $effectiveDateFrom,

                    'selected_period_to' =>
                        $effectiveDateTo,

                    'source' =>
                        'direct operational '
                        .'AgentActivityController',
                ]
            );

        $payload['single_source'] = [
            'enabled' => true,
            'agent_id' => $agent,
            'date_from' =>
                $effectiveDateFrom,
            'date_to' =>
                $effectiveDateTo,

            'lead_source' =>
                'AgentActivityController operational '
                .'scope with Zoya 3898 exception',

            'communication_source' =>
                'operational lead communication '
                .'activities',

            'contact_unit' =>
                'unique operational assigned lead',

            'event_unit' =>
                'unique operational activity',
        ];

        return response()->json(
            $payload,
            $response->getStatusCode()
        );
    }

    public function timeline(Request $request, int $lead): JsonResponse
    {
        return $this->activity->timeline($request, $lead);
    }

    private function activeAgentIds(): Collection
    {
        return DB::table('users')
            ->where('role', 'Agent')
            ->when(Schema::hasColumn('users', 'is_active'), fn (Builder $query) => $query->where('is_active', true))
            ->where(function (Builder $query): void {
                $query->whereNull('status')
                    ->orWhereRaw("LOWER(status) NOT IN ('inactive', 'disabled', 'deleted')");
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }

    private function periodKpis(Collection $agentIds, Request $request): Collection
    {
        $ids = $agentIds->map(fn ($id): int => (int) $id)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        [$from, $to] = $this->dateRange($request);
        $agents = DB::table('users')
            ->whereIn('id', $ids)
            ->get(['id', 'name'])
            ->keyBy(fn ($agent): int => (int) $agent->id);

        $metrics = $ids->mapWithKeys(function (int $agentId) use ($agents): array {
            return [$agentId => $this->emptyPeriodKpis((string) ($agents->get($agentId)?->name ?? 'Agent'))];
        });

        $this->mergeCommunicationKpis($metrics, $ids, $from, $to);

        // AGENT_ACTIVITY_WHATSAPP_SOURCE_OF_TRUTH_V3
        //
        // WhatsappController stores successful CRM replies inside
        // whatsapp_messages. Include those live rows in lead-handling
        // metrics even when a communication activity row is absent.
        $this->mergeLeadHandlingSourceOfTruth(
            $metrics,
            $ids,
            $from,
            $to
        );
        $this->mergeVoiceNoteKpis($metrics, $ids, $from, $to);
        $this->mergeTelnyxCallKpis($metrics, $ids, $from, $to);
        $this->mergeLeadSalesKpis($metrics, $ids, $from, $to);
        $this->mergeBookingKpis($metrics, $agents, $from, $to);
        $this->mergePaymentKpis($metrics, $agents, $from, $to);
        $this->mergePaymentLinkKpis($metrics, $ids, $from, $to);

        return $metrics->map(function (array $row): array {
            $row['connected_call_rate'] = $row['calls'] > 0
                ? round(($row['connected_calls'] / $row['calls']) * 100, 1)
                : 0;
            $row['average_call_duration_seconds'] = $row['connected_calls'] > 0
                ? (int) round($row['call_duration_seconds'] / $row['connected_calls'])
                : 0;
            $row['call_duration_human'] = $this->humanDurationSeconds($row['call_duration_seconds']);
            $row['average_call_duration_human'] = $this->humanDurationSeconds($row['average_call_duration_seconds']);
            $row['booking_conversion_rate'] = $row['bookings_created'] > 0
                ? round(($row['bookings_converted'] / $row['bookings_created']) * 100, 1)
                : 0;
            $row['payment_link_conversion_rate'] = $row['payment_links_requested'] > 0
                ? round(($row['payment_links_paid'] / $row['payment_links_requested']) * 100, 1)
                : 0;
            $row['quote_attribution_available'] = false;
            $row['tasks_tracking_available'] = Schema::hasTable('tasks') || Schema::hasTable('crm_tasks');

            return $row;
        });
    }

    private function emptyPeriodKpis(string $agentName): array
    {
        return [
            'agent_name' => $agentName,
            'operational_events' => 0,
            'whatsapp' => 0,
            'whatsapp_inbound' => 0,
            'whatsapp_outbound' => 0,
            'whatsapp_read' => 0,
            'whatsapp_failed' => 0,
            'whatsapp_voice_notes' => 0,
            'sms' => 0,
            'emails' => 0,
            'calls' => 0,
            'connected_calls' => 0,
            'missed_calls' => 0,
            'inbound_calls' => 0,
            'outbound_calls' => 0,
            'call_duration_seconds' => 0,
            'quoted_leads' => 0,
            'period_converted_leads' => 0,
            'period_lost_leads' => 0,
            'bookings_created' => 0,
            'bookings_converted' => 0,
            'payments_count' => 0,
            'gross_payments' => 0.0,
            'payment_links_requested' => 0,
            'payment_links_paid' => 0,
            'paid_payment_link_amount' => 0.0,
        ];
    }

    private function mergeLeadHandlingSourceOfTruth(
        Collection $metrics,
        Collection $ids,
        Carbon $from,
        Carbon $to
    ): void {
        if (
            ! Schema::hasTable('crm_leads')
            || $ids->isEmpty()
        ) {
            return;
        }

        $leadColumns =
            Schema::getColumnListing(
                'crm_leads'
            );

        if (
            ! in_array(
                'assigned_agent_id',
                $leadColumns,
                true
            )
        ) {
            return;
        }

        $hasAssignedAt =
            in_array(
                'assigned_at',
                $leadColumns,
                true
            );

        $hasFirstInquiryAt =
            in_array(
                'first_inquiry_at',
                $leadColumns,
                true
            );

        $hasFollowUpDueAt =
            in_array(
                'follow_up_due_at',
                $leadColumns,
                true
            );

        $select = array_values(
            array_intersect(
                [
                    'id',
                    'assigned_agent_id',
                    'assigned_at',
                    'first_inquiry_at',
                    'follow_up_due_at',
                    'created_at',
                ],
                $leadColumns
            )
        );

        $hasActivityTable =
            Schema::hasTable(
                'lead_communication_activities'
            );

        $hasWhatsappTables =
            Schema::hasTable(
                'whatsapp_conversations'
            )
            && Schema::hasTable(
                'whatsapp_messages'
            );

        $leads =
            DB::table('crm_leads')
                ->whereIn(
                    'assigned_agent_id',
                    $ids
                )
                ->where(
                    function (
                        Builder $period
                    ) use (
                        $from,
                        $to,
                        $hasAssignedAt,
                        $hasActivityTable,
                        $hasWhatsappTables
                    ): void {
                        $period->whereBetween(
                            $hasAssignedAt
                                ? 'crm_leads.assigned_at'
                                : 'crm_leads.created_at',
                            [
                                $from,
                                $to,
                            ]
                        );

                        if ($hasActivityTable) {
                            $period->orWhereExists(
                                function (
                                    Builder $activity
                                ) use (
                                    $from,
                                    $to
                                ): void {
                                    $activity
                                        ->selectRaw('1')
                                        ->from(
                                            'lead_communication_activities'
                                        )
                                        ->whereColumn(
                                            'lead_communication_activities'
                                            .'.lead_id',
                                            'crm_leads.id'
                                        )
                                        ->whereBetween(
                                            'lead_communication_activities'
                                            .'.occurred_at',
                                            [
                                                $from,
                                                $to,
                                            ]
                                        )
                                        ->whereRaw(
                                            "LOWER("
                                            ."COALESCE("
                                            ."lead_communication_activities"
                                            .".status, "
                                            ."''"
                                            .")) <> ?",
                                            [
                                                'simulated',
                                            ]
                                        );
                                }
                            );
                        }

                        if ($hasWhatsappTables) {
                            $period->orWhereExists(
                                function (
                                    Builder $message
                                ) use (
                                    $from,
                                    $to
                                ): void {
                                    $message
                                        ->selectRaw('1')
                                        ->from(
                                            'whatsapp_conversations '
                                            .'as truth_wc'
                                        )
                                        ->join(
                                            'whatsapp_messages '
                                            .'as truth_wm',
                                            'truth_wm'
                                            .'.conversation_id',
                                            '=',
                                            'truth_wc.id'
                                        )
                                        ->whereColumn(
                                            'truth_wc.lead_id',
                                            'crm_leads.id'
                                        )
                                        ->whereBetween(
                                            'truth_wm.created_at',
                                            [
                                                $from,
                                                $to,
                                            ]
                                        )
                                        ->whereIn(
                                            'truth_wm.direction',
                                            [
                                                'inbound',
                                                'outbound_admin',
                                                'outbound_app',
                                            ]
                                        );
                                }
                            );
                        }
                    }
                )
                ->get($select);

        if ($leads->isEmpty()) {
            return;
        }

        $leadIds =
            $leads
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->values();

        $trackedEvents = collect();

        if ($hasActivityTable) {
            $trackedEvents =
                DB::table(
                    'lead_communication_activities'
                )
                    ->whereIn(
                        'lead_id',
                        $leadIds
                    )
                    ->whereBetween(
                        'occurred_at',
                        [
                            $from,
                            $to,
                        ]
                    )
                    ->whereRaw(
                        "LOWER("
                        ."COALESCE(status, '')"
                        .") <> ?",
                        [
                            'simulated',
                        ]
                    )
                    ->get([
                        'lead_id',
                        'agent_id',
                        'direction',
                        'status',
                        'occurred_at',
                    ]);
        }

        $whatsappEvents = collect();

        if ($hasWhatsappTables) {
            $messageColumns =
                Schema::getColumnListing(
                    'whatsapp_messages'
                );

            $whatsappQuery =
                DB::table(
                    'whatsapp_messages as wm'
                )
                    ->join(
                        'whatsapp_conversations as wc',
                        'wc.id',
                        '=',
                        'wm.conversation_id'
                    )
                    ->whereIn(
                        'wc.lead_id',
                        $leadIds
                    )
                    ->whereBetween(
                        'wm.created_at',
                        [
                            $from,
                            $to,
                        ]
                    )
                    ->whereIn(
                        'wm.direction',
                        [
                            'inbound',
                            'outbound_admin',
                            'outbound_app',
                        ]
                    );

            if (
                in_array(
                    'message_type',
                    $messageColumns,
                    true
                )
            ) {
                $whatsappQuery->where(
                    'wm.message_type',
                    'whatsapp'
                );
            }

            if (
                in_array(
                    'payload',
                    $messageColumns,
                    true
                )
            ) {
                $whatsappQuery->whereRaw(
                    "COALESCE("
                    ."JSON_UNQUOTE("
                    ."JSON_EXTRACT("
                    ."wm.payload, "
                    ."'$.source'"
                    .")), '') <> ?",
                    [
                        'history',
                    ]
                );
            }

            $whatsappEvents =
                $whatsappQuery->get([
                    'wc.lead_id',
                    'wm.created_by as agent_id',
                    'wm.direction',
                    'wm.status',
                    'wm.created_at as occurred_at',
                ]);
        }

        $events =
            $trackedEvents
                ->concat($whatsappEvents)
                ->filter(
                    fn ($event): bool =>
                        filled(
                            $event->occurred_at
                            ?? null
                        )
                )
                ->groupBy(
                    fn ($event): int =>
                        (int) $event->lead_id
                );

        $reportNow = $to->copy();

        if ($reportNow->isFuture()) {
            $reportNow = now();
        }

        foreach ($ids as $agentIdValue) {
            $agentId =
                (int) $agentIdValue;

            if (! $metrics->has($agentId)) {
                continue;
            }

            $row =
                $metrics->get($agentId);

            $row['assigned'] = 0;
            $row['contacted'] = 0;
            $row['contacted_percent'] = 0;
            $row['untouched'] = 0;
            $row[
                'untouched_over_60_minutes'
            ] = 0;
            $row['customer_waiting'] = 0;
            $row['overdue'] = 0;
            $row['stale'] = 0;
            $row['high_risk'] = 0;
            $row['first_response_count'] = 0;
            $row[
                'first_response_total_minutes'
            ] = 0.0;
            $row[
                'average_first_response_minutes'
            ] = null;
            $row[
                'average_first_response_human'
            ] = 'No tracked data';
            $row['last_activity_at'] = null;

            $agentLeads =
                $leads->where(
                    'assigned_agent_id',
                    $agentId
                );

            foreach ($agentLeads as $lead) {
                $row['assigned']++;

                $leadEvents =
                    collect(
                        $events->get(
                            (int) $lead->id,
                            []
                        )
                    )
                        ->sortBy(
                            fn ($event) =>
                                Carbon::parse(
                                    $event->occurred_at
                                )->timestamp
                        )
                        ->values();

                $successfulStatuses = [
                    'queued',
                    'accepted',
                    'sent',
                    'delivered',
                    'read',
                    'completed',
                ];

                $outbound =
                    $leadEvents->filter(
                        function (
                            $event
                        ) use (
                            $agentId,
                            $successfulStatuses
                        ): bool {
                            $direction =
                                strtolower(
                                    (string) (
                                        $event->direction
                                        ?? ''
                                    )
                                );

                            $status =
                                strtolower(
                                    (string) (
                                        $event->status
                                        ?? ''
                                    )
                                );

                            return str_starts_with(
                                $direction,
                                'outbound'
                            )
                                && (int) (
                                    $event->agent_id
                                    ?? 0
                                ) === $agentId
                                && in_array(
                                    $status,
                                    $successfulStatuses,
                                    true
                                );
                        }
                    )
                        ->values();

                $inbound =
                    $leadEvents->filter(
                        fn ($event): bool =>
                            strtolower(
                                (string) (
                                    $event->direction
                                    ?? ''
                                )
                            ) === 'inbound'
                    )
                        ->values();

                $referenceAt =
                    $lead->assigned_at
                    ?? (
                        $hasFirstInquiryAt
                            ? (
                                $lead
                                    ->first_inquiry_at
                                ?? null
                            )
                            : null
                    )
                    ?? $lead->created_at
                    ?? null;

                $firstOutbound =
                    $outbound->first();

                if ($firstOutbound) {
                    $row['contacted']++;
                    $row[
                        'first_response_count'
                    ]++;

                    if ($referenceAt) {
                        $seconds =
                            Carbon::parse(
                                $referenceAt
                            )
                                ->diffInSeconds(
                                    Carbon::parse(
                                        $firstOutbound
                                            ->occurred_at
                                    ),
                                    false
                                );

                        $row[
                            'first_response_total_minutes'
                        ] += max(
                            0,
                            $seconds
                        ) / 60;
                    }
                } else {
                    $row['untouched']++;

                    if (
                        $referenceAt
                        && Carbon::parse(
                            $referenceAt
                        )->diffInMinutes(
                            $reportNow,
                            false
                        ) > 60
                    ) {
                        $row[
                            'untouched_over_60_minutes'
                        ]++;
                    }
                }

                $latestOutbound =
                    $outbound->last();

                $latestInbound =
                    $inbound->last();

                if (
                    $latestInbound
                    && (
                        ! $latestOutbound
                        || Carbon::parse(
                            $latestInbound
                                ->occurred_at
                        )->gt(
                            Carbon::parse(
                                $latestOutbound
                                    ->occurred_at
                            )
                        )
                    )
                ) {
                    $row[
                        'customer_waiting'
                    ]++;
                }

                $latestEvent =
                    $leadEvents->last();

                $latestAt =
                    $latestEvent
                        ? Carbon::parse(
                            $latestEvent
                                ->occurred_at
                        )
                        : (
                            $referenceAt
                                ? Carbon::parse(
                                    $referenceAt
                                )
                                : null
                        );

                if (
                    $latestAt
                    && (
                        ! $row[
                            'last_activity_at'
                        ]
                        || $latestAt->gt(
                            Carbon::parse(
                                $row[
                                    'last_activity_at'
                                ]
                            )
                        )
                    )
                ) {
                    $row[
                        'last_activity_at'
                    ] =
                        $latestAt
                            ->toDateTimeString();
                }

                $isOverdue =
                    $hasFollowUpDueAt
                    && filled(
                        $lead->follow_up_due_at
                        ?? null
                    )
                    && Carbon::parse(
                        $lead->follow_up_due_at
                    )->lt($reportNow);

                if ($isOverdue) {
                    $row['overdue']++;
                }

                $isStale =
                    $latestAt
                    && $latestAt->lt(
                        $reportNow
                            ->copy()
                            ->subHours(48)
                    );

                if ($isStale) {
                    $row['stale']++;
                }

                $riskCount =
                    ($firstOutbound ? 0 : 1)
                    + (
                        $latestInbound
                        && (
                            ! $latestOutbound
                            || Carbon::parse(
                                $latestInbound
                                    ->occurred_at
                            )->gt(
                                Carbon::parse(
                                    $latestOutbound
                                        ->occurred_at
                                )
                            )
                        )
                            ? 1
                            : 0
                    )
                    + ($isOverdue ? 1 : 0)
                    + ($isStale ? 1 : 0);

                if ($riskCount >= 2) {
                    $row['high_risk']++;
                }
            }

            $assigned =
                (int) $row['assigned'];

            $contacted =
                (int) $row['contacted'];

            $row['contacted_percent'] =
                $assigned > 0
                    ? round(
                        (
                            $contacted
                            / $assigned
                        ) * 100,
                        1
                    )
                    : 0;

            $responseCount =
                (int) $row[
                    'first_response_count'
                ];

            if ($responseCount > 0) {
                $averageMinutes =
                    round(
                        (
                            (float) $row[
                                'first_response_total_minutes'
                            ]
                            / $responseCount
                        ),
                        1
                    );

                $row[
                    'average_first_response_minutes'
                ] = $averageMinutes;

                $row[
                    'average_first_response_human'
                ] =
                    $this->humanDuration(
                        (int) round(
                            $averageMinutes
                            * 60
                        )
                    );
            }

            $penalty =
                (
                    $assigned > 0
                        ? (
                            (
                                (int) $row[
                                    'untouched'
                                ]
                                / $assigned
                            ) * 35
                        )
                        : 0
                )
                + (
                    $assigned > 0
                        ? (
                            (
                                (int) $row[
                                    'customer_waiting'
                                ]
                                / $assigned
                            ) * 25
                        )
                        : 0
                )
                + (
                    $assigned > 0
                        ? (
                            (
                                (int) $row[
                                    'overdue'
                                ]
                                / $assigned
                            ) * 20
                        )
                        : 0
                )
                + (
                    $assigned > 0
                        ? (
                            (
                                (int) $row[
                                    'stale'
                                ]
                                / $assigned
                            ) * 10
                        )
                        : 0
                )
                + (
                    $assigned > 0
                        ? (
                            (
                                (int) $row[
                                    'high_risk'
                                ]
                                / $assigned
                            ) * 10
                        )
                        : 0
                );

            $row['health_score'] =
                $assigned > 0
                    ? max(
                        0,
                        min(
                            100,
                            (int) round(
                                100 - $penalty
                            )
                        )
                    )
                    : 100;

            $metrics->put(
                $agentId,
                $row
            );
        }
    }

    private function selectedAgentDetailTruth(
        int $agentId,
        Request $request,
        array $periodKpis
    ): array {
        [$from, $to] =
            $this->dateRange($request);

        $reportNow =
            $to->copy();

        if ($reportNow->isFuture()) {
            $reportNow = now();
        }

        $leadColumns =
            Schema::getColumnListing(
                'crm_leads'
            );

        $assignedColumn =
            in_array(
                'assigned_at',
                $leadColumns,
                true
            )
                ? 'assigned_at'
                : 'created_at';

        $leadQuery =
            DB::table('crm_leads')
                ->where(
                    'assigned_agent_id',
                    $agentId
                )
                ->where(
                    function (
                        Builder $period
                    ) use (
                        $from,
                        $to,
                        $assignedColumn,
                        $leadColumns
                    ): void {
                        $period->whereBetween(
                            $assignedColumn,
                            [
                                $from,
                                $to,
                            ]
                        );

                        foreach (
                            [
                                'last_message_at',
                                'follow_up_due_at',
                                'next_follow_up_at',
                            ]
                            as $column
                        ) {
                            if (
                                in_array(
                                    $column,
                                    $leadColumns,
                                    true
                                )
                            ) {
                                $period->orWhereBetween(
                                    $column,
                                    [
                                        $from,
                                        $to,
                                    ]
                                );
                            }
                        }

                        if (
                            Schema::hasTable(
                                'lead_communication_activities'
                            )
                        ) {
                            $period->orWhereExists(
                                function (
                                    Builder $activity
                                ) use (
                                    $from,
                                    $to
                                ): void {
                                    $activity
                                        ->selectRaw('1')
                                        ->from(
                                            'lead_communication_activities'
                                        )
                                        ->whereColumn(
                                            'lead_communication_activities'
                                            .'.lead_id',
                                            'crm_leads.id'
                                        )
                                        ->whereBetween(
                                            'lead_communication_activities'
                                            .'.occurred_at',
                                            [
                                                $from,
                                                $to,
                                            ]
                                        )
                                        ->whereRaw(
                                            "LOWER("
                                            ."COALESCE("
                                            ."lead_communication_activities"
                                            .".status, '')"
                                            .") <> ?",
                                            [
                                                'simulated',
                                            ]
                                        );
                                }
                            );
                        }

                        if (
                            Schema::hasTable(
                                'whatsapp_conversations'
                            )
                            && Schema::hasTable(
                                'whatsapp_messages'
                            )
                        ) {
                            $period->orWhereExists(
                                function (
                                    Builder $message
                                ) use (
                                    $from,
                                    $to
                                ): void {
                                    $message
                                        ->selectRaw('1')
                                        ->from(
                                            'whatsapp_conversations '
                                            .'as truth_wc'
                                        )
                                        ->join(
                                            'whatsapp_messages '
                                            .'as truth_wm',
                                            'truth_wm'
                                            .'.conversation_id',
                                            '=',
                                            'truth_wc.id'
                                        )
                                        ->whereColumn(
                                            'truth_wc.lead_id',
                                            'crm_leads.id'
                                        )
                                        ->whereBetween(
                                            'truth_wm.created_at',
                                            [
                                                $from,
                                                $to,
                                            ]
                                        );
                                }
                            );
                        }
                    }
                );

        $leads =
            $leadQuery
                ->orderByDesc(
                    $assignedColumn
                )
                ->orderByDesc('id')
                ->get();

        $leadIds =
            $leads
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->values();

        $trackedEvents = collect();

        if (
            ! $leadIds->isEmpty()
            && Schema::hasTable(
                'lead_communication_activities'
            )
        ) {
            $trackedEvents =
                DB::table(
                    'lead_communication_activities'
                )
                    ->whereIn(
                        'lead_id',
                        $leadIds
                    )
                    ->where(
                        'agent_id',
                        $agentId
                    )
                    ->whereBetween(
                        'occurred_at',
                        [
                            $from,
                            $to,
                        ]
                    )
                    ->whereRaw(
                        "LOWER("
                        ."COALESCE(status, '')"
                        .") <> ?",
                        [
                            'simulated',
                        ]
                    )
                    ->get([
                        'id',
                        'lead_id',
                        'agent_id',
                        'channel',
                        'direction',
                        'status',
                        'occurred_at',
                    ]);
        }

        $rawWhatsapp = collect();

        if (
            ! $leadIds->isEmpty()
            && Schema::hasTable(
                'whatsapp_conversations'
            )
            && Schema::hasTable(
                'whatsapp_messages'
            )
        ) {
            $messageColumns =
                Schema::getColumnListing(
                    'whatsapp_messages'
                );

            $rawQuery =
                DB::table(
                    'whatsapp_messages as wm'
                )
                    ->join(
                        'whatsapp_conversations as wc',
                        'wc.id',
                        '=',
                        'wm.conversation_id'
                    )
                    ->whereIn(
                        'wc.lead_id',
                        $leadIds
                    )
                    ->whereBetween(
                        'wm.created_at',
                        [
                            $from,
                            $to,
                        ]
                    )
                    ->where(
                        function (
                            Builder $scope
                        ) use (
                            $agentId
                        ): void {
                            $scope
                                ->where(
                                    'wm.created_by',
                                    $agentId
                                )
                                ->orWhereRaw(
                                    "LOWER("
                                    ."COALESCE("
                                    ."wm.direction, '')"
                                    .") = ?",
                                    [
                                        'inbound',
                                    ]
                                );
                        }
                    );

            if (
                in_array(
                    'payload',
                    $messageColumns,
                    true
                )
            ) {
                $rawQuery->whereRaw(
                    "COALESCE("
                    ."JSON_UNQUOTE("
                    ."JSON_EXTRACT("
                    ."wm.payload, "
                    ."'$.source'"
                    .")), '') <> ?",
                    [
                        'history',
                    ]
                );
            }

            $rawWhatsapp =
                $rawQuery
                    ->select([
                        'wm.id',
                        'wc.lead_id',
                        'wm.created_by '
                        .'as agent_id',
                        'wm.direction',
                        'wm.status',
                        'wm.created_at '
                        .'as occurred_at',
                    ])
                    ->selectRaw(
                        "'whatsapp' as channel"
                    )
                    ->get();
        }

        $trackedByLead =
            $trackedEvents
                ->groupBy(
                    fn ($event): int =>
                        (int) $event->lead_id
                );

        $rawByLead =
            $rawWhatsapp
                ->groupBy(
                    fn ($event): int =>
                        (int) $event->lead_id
                );

        $successfulStatuses = [
            'queued',
            'accepted',
            'sent',
            'delivered',
            'read',
            'completed',
            'answered',
        ];

        $rows =
            $leads->map(
                function (
                    $lead
                ) use (
                    $agentId,
                    $from,
                    $reportNow,
                    $trackedByLead,
                    $rawByLead,
                    $successfulStatuses
                ): array {
                    $leadId =
                        (int) $lead->id;

                    $tracked =
                        collect(
                            $trackedByLead->get(
                                $leadId,
                                []
                            )
                        );

                    $hasTrackedWhatsapp =
                        $tracked->contains(
                            fn ($event): bool =>
                                strtolower(
                                    (string) (
                                        $event->channel
                                        ?? ''
                                    )
                                ) === 'whatsapp'
                        );

                    $events =
                        $tracked->concat(
                            $hasTrackedWhatsapp
                                ? collect()
                                : collect(
                                    $rawByLead->get(
                                        $leadId,
                                        []
                                    )
                                )
                        )
                            ->filter(
                                fn ($event): bool =>
                                    filled(
                                        $event->occurred_at
                                        ?? null
                                    )
                            )
                            ->sortBy(
                                fn ($event) =>
                                    Carbon::parse(
                                        $event
                                            ->occurred_at
                                    )->timestamp
                            )
                            ->values();

                    $outbound =
                        $events->filter(
                            function (
                                $event
                            ) use (
                                $agentId,
                                $successfulStatuses
                            ): bool {
                                $direction =
                                    strtolower(
                                        (string) (
                                            $event->direction
                                            ?? ''
                                        )
                                    );

                                $status =
                                    strtolower(
                                        (string) (
                                            $event->status
                                            ?? ''
                                        )
                                    );

                                return str_starts_with(
                                    $direction,
                                    'outbound'
                                )
                                    && (
                                        (int) (
                                            $event->agent_id
                                            ?? 0
                                        ) === $agentId
                                    )
                                    && in_array(
                                        $status,
                                        $successfulStatuses,
                                        true
                                    );
                            }
                        )->values();

                    $inbound =
                        $events->filter(
                            fn ($event): bool =>
                                strtolower(
                                    (string) (
                                        $event->direction
                                        ?? ''
                                    )
                                ) === 'inbound'
                        )->values();

                    $referenceAt =
                        $lead->assigned_at
                        ?? $lead->first_inquiry_at
                        ?? $lead->created_at
                        ?? null;

                    $latestOutbound =
                        $outbound->last();

                    $latestInbound =
                        $inbound->last();

                    $untouched =
                        $outbound->isEmpty();

                    $untouchedOver60 =
                        $untouched
                        && $referenceAt
                        && Carbon::parse(
                            $referenceAt
                        )->diffInMinutes(
                            $reportNow,
                            false
                        ) > 60;

                    $customerWaiting =
                        $latestInbound
                        && (
                            ! $latestOutbound
                            || Carbon::parse(
                                $latestInbound
                                    ->occurred_at
                            )->gt(
                                Carbon::parse(
                                    $latestOutbound
                                        ->occurred_at
                                )
                            )
                        );

                    $followUpAt =
                        $lead->follow_up_due_at
                        ?? $lead->next_follow_up_at
                        ?? null;

                    $overdue =
                        filled($followUpAt)
                        && Carbon::parse(
                            $followUpAt
                        )->lt($reportNow);

                    $latestEvent =
                        $events->last();

                    $latestAt =
                        $latestEvent
                            ? Carbon::parse(
                                $latestEvent
                                    ->occurred_at
                            )
                            : (
                                filled(
                                    $lead->last_message_at
                                    ?? null
                                )
                                    ? Carbon::parse(
                                        $lead
                                            ->last_message_at
                                    )
                                    : (
                                        $referenceAt
                                            ? Carbon::parse(
                                                $referenceAt
                                            )
                                            : $from->copy()
                                    )
                            );

                    $stale =
                        $latestAt->lt(
                            $reportNow
                                ->copy()
                                ->subHours(48)
                        );

                    $riskCount =
                        ($customerWaiting ? 1 : 0)
                        + (
                            $untouchedOver60
                                ? 1
                                : 0
                        )
                        + ($overdue ? 1 : 0)
                        + ($stale ? 1 : 0);

                    $highRisk =
                        $riskCount >= 2;

                    $riskFlags = [];

                    if ($customerWaiting) {
                        $riskFlags[] =
                            'customer_waiting';
                    }

                    if ($untouchedOver60) {
                        $riskFlags[] =
                            'untouched_over_60m';
                    }

                    if ($overdue) {
                        $riskFlags[] =
                            'follow_up_overdue';
                    }

                    if ($stale) {
                        $riskFlags[] =
                            'stale_48h';
                    }

                    if ($highRisk) {
                        $riskFlags[] =
                            'high_risk';
                    }

                    $channels =
                        $events
                            ->pluck('channel')
                            ->map(
                                fn ($channel): string =>
                                    strtolower(
                                        (string) $channel
                                    )
                            )
                            ->filter()
                            ->unique()
                            ->values()
                            ->all();

                    return [
                        'id' => $leadId,
                        'name' =>
                            $lead->name
                            ?? 'Unnamed lead',

                        'phone' =>
                            $lead->phone
                            ?? $lead
                                ->normalized_phone
                            ?? null,

                        'email' =>
                            $lead->email
                            ?? null,

                        'destination' =>
                            $lead->destination
                            ?? null,

                        'stage' =>
                            $lead->stage
                            ?? null,

                        'inquiry_status' =>
                            $lead->inquiry_status
                            ?? null,

                        'assigned_at' =>
                            $lead->assigned_at
                            ?? $lead->created_at
                            ?? null,

                        'last_activity_at' =>
                            $latestAt
                                ->toDateTimeString(),

                        'next_follow_up' =>
                            $followUpAt,

                        'contacted' =>
                            ! $untouched,

                        'untouched' =>
                            $untouched,

                        'untouched_over_60_minutes' =>
                            $untouchedOver60,

                        'customer_waiting' =>
                            (bool) $customerWaiting,

                        'overdue' =>
                            $overdue,

                        'stale' =>
                            $stale,

                        'high_risk' =>
                            $highRisk,

                        'risk_flags' =>
                            $riskFlags,

                        'channels' =>
                            $channels,
                    ];
                }
            );

        $priorityCounts = [
            'all' => $rows->count(),

            'customer_waiting' =>
                $rows->where(
                    'customer_waiting',
                    true
                )->count(),

            'untouched' =>
                $rows->where(
                    'untouched',
                    true
                )->count(),

            'overdue' =>
                $rows->where(
                    'overdue',
                    true
                )->count(),

            'needs_attention' =>
                $rows->where(
                    'high_risk',
                    true
                )->count(),
        ];

        $priority =
            strtolower(
                trim(
                    (string) $request
                        ->query(
                            'priority',
                            'needs_attention'
                        )
                )
            );

        $filtered = match ($priority) {
            'customer_waiting' =>
                $rows->where(
                    'customer_waiting',
                    true
                ),

            'untouched' =>
                $rows->where(
                    'untouched',
                    true
                ),

            'overdue' =>
                $rows->where(
                    'overdue',
                    true
                ),

            'all' =>
                $rows,

            default =>
                $rows->where(
                    'high_risk',
                    true
                ),
        };

        $statusFilter =
            strtolower(
                trim(
                    (string) $request
                        ->query(
                            'status',
                            ''
                        )
                )
            );

        if ($statusFilter !== '') {
            $statusTokens =
                collect(
                    preg_split(
                        '/[\s,]+/',
                        $statusFilter
                    ) ?: []
                )
                    ->filter()
                    ->values();

            $filtered =
                $filtered->filter(
                    function (
                        array $row
                    ) use (
                        $statusTokens
                    ): bool {
                        $haystack =
                            strtolower(
                                trim(
                                    (
                                        $row['stage']
                                        ?? ''
                                    )
                                    .' '
                                    .(
                                        $row[
                                            'inquiry_status'
                                        ]
                                        ?? ''
                                    )
                                )
                            );

                        return $statusTokens
                            ->contains(
                                fn ($token): bool =>
                                    str_contains(
                                        $haystack,
                                        $token
                                    )
                            );
                    }
                );
        }

        $channel =
            strtolower(
                trim(
                    (string) $request
                        ->query(
                            'channel',
                            ''
                        )
                )
            );

        if ($channel !== '') {
            $filtered =
                $filtered->filter(
                    fn (array $row): bool =>
                        in_array(
                            $channel,
                            $row['channels'],
                            true
                        )
                );
        }

        $search =
            strtolower(
                trim(
                    (string) $request
                        ->query(
                            'search',
                            ''
                        )
                )
            );

        if ($search !== '') {
            $filtered =
                $filtered->filter(
                    function (
                        array $row
                    ) use (
                        $search
                    ): bool {
                        $haystack =
                            strtolower(
                                implode(
                                    ' ',
                                    [
                                        $row['name']
                                            ?? '',
                                        $row['phone']
                                            ?? '',
                                        $row['email']
                                            ?? '',
                                        $row[
                                            'destination'
                                        ]
                                            ?? '',
                                    ]
                                )
                            );

                        return str_contains(
                            $haystack,
                            $search
                        );
                    }
                );
        }

        $filtered =
            $filtered
                ->sort(
                    function (
                        array $left,
                        array $right
                    ): int {
                        $leftRank =
                            $left[
                                'customer_waiting'
                            ]
                                ? 1
                                : (
                                    $left[
                                        'overdue'
                                    ]
                                        ? 2
                                        : (
                                            $left[
                                                'untouched_over_60_minutes'
                                            ]
                                                ? 3
                                                : (
                                                    $left[
                                                        'stale'
                                                    ]
                                                        ? 4
                                                        : 5
                                                )
                                        )
                                );

                        $rightRank =
                            $right[
                                'customer_waiting'
                            ]
                                ? 1
                                : (
                                    $right[
                                        'overdue'
                                    ]
                                        ? 2
                                        : (
                                            $right[
                                                'untouched_over_60_minutes'
                                            ]
                                                ? 3
                                                : (
                                                    $right[
                                                        'stale'
                                                    ]
                                                        ? 4
                                                        : 5
                                                )
                                        )
                                );

                        if (
                            $leftRank
                            !== $rightRank
                        ) {
                            return $leftRank
                                <=> $rightRank;
                        }

                        return strcmp(
                            (string) (
                                $right[
                                    'last_activity_at'
                                ]
                                ?? ''
                            ),
                            (string) (
                                $left[
                                    'last_activity_at'
                                ]
                                ?? ''
                            )
                        );
                    }
                )
                ->values();

        $page =
            max(
                1,
                (int) $request
                    ->query(
                        'page',
                        1
                    )
            );

        $perPage =
            min(
                100,
                max(
                    10,
                    (int) $request
                        ->query(
                            'per_page',
                            25
                        )
                )
            );

        $total =
            $filtered->count();

        $pageRows =
            $filtered
                ->slice(
                    ($page - 1)
                    * $perPage,
                    $perPage
                )
                ->values();

        $insights = [];

        if (
            (
                $periodKpis[
                    'customer_waiting'
                ]
                ?? 0
            ) > 0
        ) {
            $insights[] = [
                'type' => 'warning',

                'text' =>
                    (
                        $periodKpis[
                            'customer_waiting'
                        ]
                        ?? 0
                    )
                    .' selected-agent customers '
                    .'are waiting for a reply.',
            ];
        }

        if (
            (
                $periodKpis[
                    'untouched_over_60_minutes'
                ]
                ?? 0
            ) > 0
        ) {
            $insights[] = [
                'type' => 'danger',

                'text' =>
                    (
                        $periodKpis[
                            'untouched_over_60_minutes'
                        ]
                        ?? 0
                    )
                    .' selected-agent leads have '
                    .'no successful CRM outbound '
                    .'after 60 minutes.',
            ];
        }

        if (
            (
                $periodKpis['overdue']
                ?? 0
            ) > 0
        ) {
            $insights[] = [
                'type' => 'warning',

                'text' =>
                    (
                        $periodKpis[
                            'overdue'
                        ]
                        ?? 0
                    )
                    .' selected-agent follow-ups '
                    .'are overdue.',
            ];
        }

        if ($insights === []) {
            $insights[] = [
                'type' => 'good',

                'text' =>
                    'No selected-agent '
                    .'accountability risks '
                    .'were detected.',
            ];
        }

        $sevenDayFrom =
            now()
                ->subDays(6)
                ->startOfDay();

        $sevenDayEvents = collect();

        if (
            Schema::hasTable(
                'lead_communication_activities'
            )
        ) {
            $sevenDayEvents =
                DB::table(
                    'lead_communication_activities'
                )
                    ->where(
                        'agent_id',
                        $agentId
                    )
                    ->whereBetween(
                        'occurred_at',
                        [
                            $sevenDayFrom,
                            now()->endOfDay(),
                        ]
                    )
                    ->whereRaw(
                        "LOWER("
                        ."COALESCE(status, '')"
                        .") <> ?",
                        [
                            'simulated',
                        ]
                    )
                    ->orderBy('occurred_at')
                    ->get([
                        'id',
                        'occurred_at',
                    ]);
        }

        $sevenDayTrend =
            collect(
                range(6, 0)
            )->map(
                function (
                    int $offset
                ) use (
                    $sevenDayEvents
                ): array {
                    $day =
                        now()
                            ->subDays(
                                $offset
                            )
                            ->toDateString();

                    return [
                        'date' => $day,

                        'count' =>
                            $sevenDayEvents
                                ->filter(
                                    fn ($event): bool =>
                                        Carbon::parse(
                                            $event
                                                ->occurred_at
                                        )
                                            ->toDateString()
                                        === $day
                                )
                                ->unique('id')
                                ->count(),
                    ];
                }
            )->values()->all();

        return [
            'leads' =>
                $pageRows->all(),

            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,

                'last_page' =>
                    max(
                        1,
                        (int) ceil(
                            $total
                            / $perPage
                        )
                    ),
            ],

            'priority_counts' =>
                $priorityCounts,

            'coverage' => [
                'performance_assigned' =>
                    (int) (
                        $periodKpis[
                            'assigned'
                        ]
                        ?? 0
                    ),

                'historical_untracked' =>
                    0,

                'non_agent_assignments' =>
                    0,

                'selected_agent_id' =>
                    $agentId,

                'selected_period_from' =>
                    $from->toDateString(),

                'selected_period_to' =>
                    $to->toDateString(),

                'source' =>
                    'selected-agent single truth',
            ],

            'insights' =>
                $insights,

            'alert_strip' => [
                [
                    'key' =>
                        'customer_waiting',

                    'label' =>
                        'Customers Waiting',

                    'count' =>
                        (int) (
                            $periodKpis[
                                'customer_waiting'
                            ]
                            ?? 0
                        ),
                ],

                [
                    'key' =>
                        'untouched',

                    'label' =>
                        'Untouched Leads',

                    'count' =>
                        (int) (
                            $periodKpis[
                                'untouched'
                            ]
                            ?? 0
                        ),
                ],

                [
                    'key' =>
                        'overdue',

                    'label' =>
                        'Follow-ups Overdue',

                    'count' =>
                        (int) (
                            $periodKpis[
                                'overdue'
                            ]
                            ?? 0
                        ),
                ],

                [
                    'key' =>
                        'needs_attention',

                    'label' =>
                        'High-Risk Leads',

                    'count' =>
                        (int) (
                            $periodKpis[
                                'high_risk'
                            ]
                            ?? 0
                        ),
                ],
            ],

            'seven_day_trend' =>
                $sevenDayTrend,
        ];
    }

    private function mergeCommunicationKpis(Collection $metrics, Collection $ids, Carbon $from, Carbon $to): void
    {
        if (! Schema::hasTable('lead_communication_activities')) {
            return;
        }

        $rows = DB::table('lead_communication_activities')
            ->whereIn('agent_id', $ids)
            ->whereBetween('occurred_at', [$from, $to])
            ->whereRaw("LOWER(COALESCE(status, '')) <> 'simulated'")
            ->get(['agent_id', 'channel', 'direction', 'status']);

        foreach ($rows as $event) {
            $agentId = (int) $event->agent_id;
            if (! $metrics->has($agentId)) continue;

            $row = $metrics->get($agentId);
            $channel = strtolower((string) $event->channel);
            $direction = strtolower((string) $event->direction);
            $status = strtolower((string) $event->status);
            $row['operational_events']++;

            if ($channel === 'whatsapp') {
                $row['whatsapp']++;
                if ($direction === 'inbound') $row['whatsapp_inbound']++;
                if ($direction === 'outbound') $row['whatsapp_outbound']++;
                if ($status === 'read') $row['whatsapp_read']++;
                if (in_array($status, ['failed', 'undelivered', 'rejected'], true)) $row['whatsapp_failed']++;
            } elseif ($channel === 'sms') {
                $row['sms']++;
            } elseif ($channel === 'email') {
                $row['emails']++;
            }

            $metrics->put($agentId, $row);
        }
    }

    private function mergeVoiceNoteKpis(Collection $metrics, Collection $ids, Carbon $from, Carbon $to): void
    {
        if (! Schema::hasTable('whatsapp_messages') || ! Schema::hasColumn('whatsapp_messages', 'created_by')) {
            return;
        }

        $rows = DB::table('whatsapp_messages')
            ->select('created_by', DB::raw('COUNT(*) as aggregate'))
            ->whereIn('created_by', $ids)
            ->whereRaw("LOWER(COALESCE(direction, '')) LIKE 'outbound%'")
            ->whereBetween('created_at', [$from, $to])
            ->where(function (Builder $query): void {
                $query->whereRaw("LOWER(COALESCE(mime_type, '')) LIKE 'audio/%'")
                    ->orWhereRaw("LOWER(COALESCE(filename, '')) REGEXP '\\.(ogg|opus|webm|mp3|m4a|mp4)$'");
            })
            ->groupBy('created_by')
            ->get();

        foreach ($rows as $voiceNotes) {
            $agentId = (int) $voiceNotes->created_by;
            if (! $metrics->has($agentId)) continue;
            $row = $metrics->get($agentId);
            $row['whatsapp_voice_notes'] = (int) $voiceNotes->aggregate;
            $metrics->put($agentId, $row);
        }
    }

    private function mergeTelnyxCallKpis(Collection $metrics, Collection $ids, Carbon $from, Carbon $to): void
    {
        if (! Schema::hasTable('telnyx_call_sessions')) {
            return;
        }

        $columns = Schema::getColumnListing('telnyx_call_sessions');
        $wanted = array_values(array_intersect([
            'agent_id', 'direction', 'status', 'bridged_at', 'customer_answered_at',
            'agent_answered_at', 'ended_at', 'created_at', 'failure_reason',
        ], $columns));

        $calls = DB::table('telnyx_call_sessions')
            ->whereIn('agent_id', $ids)
            ->whereBetween('created_at', [$from, $to])
            ->get($wanted === [] ? ['*'] : $wanted);

        foreach ($calls as $call) {
            $agentId = (int) $call->agent_id;
            if (! $metrics->has($agentId)) continue;

            $row = $metrics->get($agentId);
            $row['calls']++;
            $direction = strtolower((string) ($call->direction ?? ''));
            if ($direction === 'inbound') $row['inbound_calls']++;
            if ($direction === 'outbound') $row['outbound_calls']++;

            $connectedAt = $call->bridged_at ?? $call->customer_answered_at ?? null;
            $connected = ! empty($connectedAt)
                || (! empty($call->agent_answered_at) && ! empty($call->customer_answered_at));

            if ($connected) {
                $row['connected_calls']++;
                if (! empty($call->ended_at)) {
                    $start = Carbon::parse($connectedAt ?: $call->agent_answered_at);
                    $end = Carbon::parse($call->ended_at);
                    $row['call_duration_seconds'] += max(0, $start->diffInSeconds($end, false));
                }
            } else {
                $status = strtolower((string) ($call->status ?? ''));
                if (! in_array($status, ['new', 'ringing', 'bridging', 'active'], true)) {
                    $row['missed_calls']++;
                }
            }

            $metrics->put($agentId, $row);
        }
    }

    private function mergeLeadSalesKpis(Collection $metrics, Collection $ids, Carbon $from, Carbon $to): void
    {
        if (! Schema::hasTable('crm_leads')) {
            return;
        }

        $dateColumn = Schema::hasColumn('crm_leads', 'updated_at') ? 'updated_at' : 'created_at';
        $rows = DB::table('crm_leads')
            ->whereIn('assigned_agent_id', $ids)
            ->whereBetween($dateColumn, [$from, $to])
            ->get(['assigned_agent_id', 'stage', 'inquiry_status']);

        foreach ($rows as $lead) {
            $agentId = (int) $lead->assigned_agent_id;
            if (! $metrics->has($agentId)) continue;
            $row = $metrics->get($agentId);
            $status = strtolower(trim((string) $lead->stage.' '.(string) $lead->inquiry_status));

            if (str_contains($status, 'quoted') || str_contains($status, 'negotiation') || str_contains($status, 'payment pending') || str_contains($status, 'ticket issued') || str_contains($status, 'completed')) {
                $row['quoted_leads']++;
            }
            if (str_contains($status, 'converted') || str_contains($status, 'completed') || str_contains($status, 'ticket issued')) {
                $row['period_converted_leads']++;
            }
            if (str_contains($status, 'lost') || str_contains($status, 'not interested') || str_contains($status, 'invalid')) {
                $row['period_lost_leads']++;
            }

            $metrics->put($agentId, $row);
        }
    }

    private function mergeBookingKpis(Collection $metrics, Collection $agents, Carbon $from, Carbon $to): void
    {
        if (! Schema::hasTable('bookings')) {
            return;
        }

        $columns = Schema::getColumnListing('bookings');
        $dateColumn = in_array('booking_date', $columns, true) ? 'booking_date' : 'created_at';
        $select = array_values(array_intersect(['id', 'lead_id', 'agent_name', 'status', $dateColumn], $columns));
        $bookings = DB::table('bookings')
            ->where(function (Builder $query) use ($dateColumn, $from, $to): void {
                $query->whereBetween($dateColumn, [$from, $to]);
                if ($dateColumn !== 'created_at') {
                    $query->orWhere(function (Builder $fallback) use ($dateColumn, $from, $to): void {
                        $fallback->whereNull($dateColumn)->whereBetween('created_at', [$from, $to]);
                    });
                }
            })
            ->get($select);
        $nameMap = $agents->mapWithKeys(fn ($agent) => [strtolower(trim((string) $agent->name)) => (int) $agent->id]);
        $leadIds = $bookings->pluck('lead_id')->filter()->unique()->values();
        $leadAgents = $leadIds->isEmpty()
            ? collect()
            : DB::table('crm_leads')->whereIn('id', $leadIds)->pluck('assigned_agent_id', 'id');

        foreach ($bookings as $booking) {
            $agentId = $booking->lead_id ? (int) ($leadAgents[$booking->lead_id] ?? 0) : 0;
            if ($agentId === 0) {
                $agentId = (int) ($nameMap[strtolower(trim((string) ($booking->agent_name ?? '')))] ?? 0);
            }
            if (! $metrics->has($agentId)) continue;

            $row = $metrics->get($agentId);
            $row['bookings_created']++;
            if (in_array(strtolower((string) ($booking->status ?? '')), ['confirmed', 'ticketed', 'completed', 'issued'], true)) {
                $row['bookings_converted']++;
            }
            $metrics->put($agentId, $row);
        }
    }

    private function mergePaymentKpis(Collection $metrics, Collection $agents, Carbon $from, Carbon $to): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        $columns = Schema::getColumnListing('payments');
        $dateColumn = in_array('payment_date', $columns, true) ? 'payment_date' : 'created_at';
        $select = array_values(array_intersect(['agent_id', 'agent_name', 'status', 'amount', $dateColumn], $columns));
        $payments = DB::table('payments')
            ->where(function (Builder $query) use ($dateColumn, $from, $to): void {
                $query->whereBetween($dateColumn, [$from, $to]);
                if ($dateColumn !== 'created_at') {
                    $query->orWhere(function (Builder $fallback) use ($dateColumn, $from, $to): void {
                        $fallback->whereNull($dateColumn)->whereBetween('created_at', [$from, $to]);
                    });
                }
            })
            ->whereRaw("LOWER(COALESCE(status, '')) = 'paid'")
            ->get($select);
        $nameMap = $agents->mapWithKeys(fn ($agent) => [strtolower(trim((string) $agent->name)) => (int) $agent->id]);

        foreach ($payments as $payment) {
            $agentId = (int) ($payment->agent_id ?? 0);
            if ($agentId === 0) {
                $agentId = (int) ($nameMap[strtolower(trim((string) ($payment->agent_name ?? '')))] ?? 0);
            }
            if (! $metrics->has($agentId)) continue;
            $row = $metrics->get($agentId);
            $row['payments_count']++;
            $row['gross_payments'] += (float) ($payment->amount ?? 0);
            $metrics->put($agentId, $row);
        }
    }

    private function mergePaymentLinkKpis(Collection $metrics, Collection $ids, Carbon $from, Carbon $to): void
    {
        if (! Schema::hasTable('payment_link_requests')) {
            return;
        }

        $rows = DB::table('payment_link_requests')
            ->whereIn('agent_id', $ids)
            ->whereBetween('created_at', [$from, $to])
            ->get(['agent_id', 'status', 'paid_amount', 'amount']);

        foreach ($rows as $link) {
            $agentId = (int) $link->agent_id;
            if (! $metrics->has($agentId)) continue;
            $row = $metrics->get($agentId);
            $row['payment_links_requested']++;
            if (strtolower((string) $link->status) === 'paid') {
                $row['payment_links_paid']++;
                $row['paid_payment_link_amount'] += (float) (($link->paid_amount ?? 0) ?: ($link->amount ?? 0));
            }
            $metrics->put($agentId, $row);
        }
    }

    private function dateRange(Request $request): array
    {
        $from = $request->query('date_from')
            ? Carbon::parse((string) $request->query('date_from'))->startOfDay()
            : now()->subDays(30)->startOfDay();
        $to = $request->query('date_to')
            ? Carbon::parse((string) $request->query('date_to'))->endOfDay()
            : now()->endOfDay();

        return [$from, $to];
    }

    private function totals(Collection $agents, array $original): array
    {
        $responseCount = (int) $agents->sum('first_response_count');
        $responseTotal = (float) $agents->sum('first_response_total_minutes');
        $averageMinutes = $responseCount > 0 ? round($responseTotal / $responseCount, 1) : null;
        $assigned = (int) $agents->sum('assigned');
        $contacted = (int) $agents->sum('contacted');
        $calls = (int) $agents->sum('calls');
        $connectedCalls = (int) $agents->sum('connected_calls');
        $callDuration = (int) $agents->sum('call_duration_seconds');
        $bookingsCreated = (int) $agents->sum('bookings_created');
        $bookingsConverted = (int) $agents->sum('bookings_converted');
        $linksRequested = (int) $agents->sum('payment_links_requested');
        $linksPaid = (int) $agents->sum('payment_links_paid');

        return [
            ...$original,
            'agents' => $agents->count(),
            'total_agent_accounts' => $agents->count(),
            'online_agents' => $agents->where('presence_status', 'online')->count(),
            'away_agents' => $agents->where('presence_status', 'away')->count(),
            'offline_agents' => $agents->where('presence_status', 'offline')->count(),
            'assigned' => $assigned,
            'contacted' => $contacted,
            'contacted_percent' => $assigned > 0 ? round(($contacted / $assigned) * 100, 1) : 0,
            'untouched' => (int) $agents->sum('untouched'),
            'untouched_over_60_minutes' => (int) $agents->sum('untouched_over_60_minutes'),
            'customer_waiting' => (int) $agents->sum('customer_waiting'),
            'overdue' => (int) $agents->sum('overdue'),
            'stale' => (int) $agents->sum('stale'),
            'high_risk' => (int) $agents->sum('high_risk'),
            'converted' => (int) $agents->sum('converted'),
            'lost' => (int) $agents->sum('lost'),
            'operational_events' => (int) $agents->sum('operational_events'),
            'whatsapp' => (int) $agents->sum('whatsapp'),
            'whatsapp_inbound' => (int) $agents->sum('whatsapp_inbound'),
            'whatsapp_outbound' => (int) $agents->sum('whatsapp_outbound'),
            'whatsapp_read' => (int) $agents->sum('whatsapp_read'),
            'whatsapp_failed' => (int) $agents->sum('whatsapp_failed'),
            'whatsapp_voice_notes' => (int) $agents->sum('whatsapp_voice_notes'),
            'sms' => (int) $agents->sum('sms'),
            'calls' => $calls,
            'connected_calls' => $connectedCalls,
            'missed_calls' => (int) $agents->sum('missed_calls'),
            'inbound_calls' => (int) $agents->sum('inbound_calls'),
            'outbound_calls' => (int) $agents->sum('outbound_calls'),
            'connected_call_rate' => $calls > 0 ? round(($connectedCalls / $calls) * 100, 1) : 0,
            'emails' => (int) $agents->sum('emails'),
            'call_duration_seconds' => $callDuration,
            'call_duration_human' => $this->humanDurationSeconds($callDuration),
            'average_call_duration_seconds' => $connectedCalls > 0 ? (int) round($callDuration / $connectedCalls) : 0,
            'average_call_duration_human' => $this->humanDurationSeconds($connectedCalls > 0 ? (int) round($callDuration / $connectedCalls) : 0),
            'quoted_leads' => (int) $agents->sum('quoted_leads'),
            'period_converted_leads' => (int) $agents->sum('period_converted_leads'),
            'period_lost_leads' => (int) $agents->sum('period_lost_leads'),
            'bookings_created' => $bookingsCreated,
            'bookings_converted' => $bookingsConverted,
            'booking_conversion_rate' => $bookingsCreated > 0 ? round(($bookingsConverted / $bookingsCreated) * 100, 1) : 0,
            'payments_count' => (int) $agents->sum('payments_count'),
            'gross_payments' => (float) $agents->sum('gross_payments'),
            'payment_links_requested' => $linksRequested,
            'payment_links_paid' => $linksPaid,
            'payment_link_conversion_rate' => $linksRequested > 0 ? round(($linksPaid / $linksRequested) * 100, 1) : 0,
            'paid_payment_link_amount' => (float) $agents->sum('paid_payment_link_amount'),
            'average_first_response_minutes' => $averageMinutes,
            'average_first_response_human' => $averageMinutes === null
                ? 'No tracked data'
                : $this->humanDuration((int) round($averageMinutes * 60)),
            'last_activity_at' => $agents->pluck('last_activity_at')->filter()->sort()->last(),
        ];
    }

    private function recommendedFocus(array $totals): string
    {
        return match (true) {
            ($totals['customer_waiting'] ?? 0) > 0 => 'Reply to customers who are waiting.',
            ($totals['untouched_over_60_minutes'] ?? 0) > 0 => 'Contact untouched assigned leads.',
            ($totals['overdue'] ?? 0) > 0 => 'Complete overdue follow-ups.',
            ($totals['missed_calls'] ?? 0) > 0 => 'Review missed Telnyx calls and call customers back.',
            ($totals['stale'] ?? 0) > 0 => 'Review stale leads with no recent activity.',
            default => 'No urgent agent risks detected.',
        };
    }

    private function humanDuration(int $seconds): string
    {
        $minutes = max(0, (int) round($seconds / 60));

        if ($minutes < 60) {
            return max(1, $minutes).' min';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $hours.'h'.($remainingMinutes > 0 ? ' '.$remainingMinutes.'m' : '');
    }

    private function humanDurationSeconds(int $seconds): string
    {
        if ($seconds <= 0) return '0 min';
        if ($seconds < 60) return $seconds.' sec';
        $minutes = intdiv($seconds, 60);
        $remainingSeconds = $seconds % 60;
        if ($minutes < 60) return $minutes.'m'.($remainingSeconds > 0 ? ' '.$remainingSeconds.'s' : '');
        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $hours.'h'.($remainingMinutes > 0 ? ' '.$remainingMinutes.'m' : '');
    }
}
