<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SplFileObject;

class CrmOverviewService
{
    private const LIVE_LEAD_SOURCES = ['whatsapp', 'whatsapp_campaign_response', 'meta_ads'];

    private const WHATSAPP_SOURCES = ['whatsapp', 'whatsapp_campaign_response'];

    private const CLOSED_STATUSES = ['converted', 'lost', 'draft', 'not_interested', 'invalid', 'duplicate', 'closed', 'archived', 'deleted'];

    public function __construct(
        private WhatsappReadStateService $whatsappReadStates,
        private LeadIdentityService $leadIdentity,
        private LeadControlStatsService $leadControlStats,
    ) {}

    public function summary(array $filters = []): array
    {
        // DASHBOARD_TRUTH_METRICS_V1
        // All operational reporting follows the
        // configured RR Travels London timezone.
        $timezone = (string) config(
            'app.timezone',
            'Europe/London'
        );
        $now = CarbonImmutable::now($timezone);
        $range = $this->dateRange($filters, $now);
        $todayRange = $this->dateRange(['period' => 'today'], $now);
        $monthRange = $this->dateRange(['period' => 'this_month'], $now);
        $today = $now->toDateString();

        $whatsappStats = $this->whatsappReadStates->dashboardStats(0);
        $leadRange = $this->leadRangeQuery($range);
        $todayLeadRange = $this->leadRangeQuery($todayRange);
        $leadControlRange = $this->leadControlRangeQuery($range);
        $todayLeadControlRange = $this->leadControlRangeQuery($todayRange);

        $followUps = $this->followUpStats($range, $now);
        $finance = $this->financeSnapshot($todayRange, $monthRange);
        $booking = $this->bookingSnapshot($range, $now);
        $esign = $this->esignSnapshot($todayRange);
        $safety = $this->safetySnapshot($now);
        $googleSheetSyncHealth = $this->googleSheetSyncHealth($todayRange);
        $whatsappOps = $this->whatsappOperations($whatsappStats, $now);

        return [
            'range' => [
                'period' => $range['period'],
                'label' => $range['label'],
                'date_from' => $range['from']?->toDateString(),
                'date_to' => $range['to']?->subSecond()->toDateString(),
                'generated_at' => $now->toDateTimeString(),
            ],
            'stats' => [
                'active_leads' => $this->leadIdentity->countUnique($this->active('crm_leads', 'leads')->where('stage', '!=', 'Completed')),
                'customers' => $this->active('crm_customers', 'customers')->count(),
                'confirmed_bookings' => $this->active('bookings', 'bookings')->where('status', 'Confirmed')->count(),
                'monthly_revenue' => $finance['this_month_revenue'],
                'online_agents' => DB::table('users')
                    ->where('role', 'Agent')
                    ->whereRaw(
                        'LOWER(COALESCE(status, "")) = ?',
                        ['active']
                    )
                    ->whereNotNull('last_seen_at')
                    ->where(
                        'last_seen_at',
                        '>=',
                        $now->subSeconds(75)
                            ->toDateTimeString()
                    )
                    ->where(
                        'name',
                        'not like',
                        'QA%'
                    )
                    ->where(
                        'email',
                        'not like',
                        '%@rrtravels.local'
                    )
                    ->count(),
                'open_chats' => $whatsappStats['open_chats'],
                'pending_chats' => $whatsappStats['pending_chats'],
                'unread_conversations' => $whatsappStats['unread_conversations'],
                'live_conversations_count' => $whatsappStats['live_conversations_count'],
                'imported_history_conversations_excluded' => $whatsappStats['imported_history_conversations_excluded'] ?? 0,
                'whatsapp_stats_updated_at' => $now->toDateTimeString(),
                // DASHBOARD_ALL_SOURCE_LEAD_TOTALS_V1
                //
                // Dashboard totals include every genuinely new
                // lead in the selected inquiry-date range:
                // WhatsApp, Meta Ads, Google Sheet and manual.
                // Google Sheet sync-only updates are not counted.
                'todays_leads' => $this->leadIdentity->countUnique(clone $todayLeadRange),
                'todays_whatsapp_leads' => $this->leadIdentity->countUnique((clone $todayLeadControlRange)->whereIn('crm_leads.source', self::WHATSAPP_SOURCES)),
                'todays_meta_ads_leads' => $this->leadIdentity->countUnique((clone $todayLeadControlRange)->where('crm_leads.source', 'meta_ads')),
                'todays_google_sheet_leads' => $this->leadIdentity->countUnique((clone $todayLeadRange)->where('crm_leads.source', 'google_sheet')),
                'google_sheet_synced_today' => $googleSheetSyncHealth['synced_today'],
                'google_sheet_new_imported_today' => $googleSheetSyncHealth['imported_new_today'],
                'google_sheet_updated_today' => $googleSheetSyncHealth['updated_existing_today'],
                'todays_bookings' => $this->bookingRangeQuery($todayRange)->count(),
                'todays_revenue' => $finance['today_revenue'],
                'selected_total_leads' => $this->leadIdentity->countUnique(clone $leadRange),
                'selected_whatsapp_leads' => $this->leadIdentity->countUnique((clone $leadControlRange)->whereIn('crm_leads.source', self::WHATSAPP_SOURCES)),
                'selected_meta_ads_leads' => $this->leadIdentity->countUnique((clone $leadControlRange)->where('crm_leads.source', 'meta_ads')),
                'selected_google_sheet_leads' => $this->leadIdentity->countUnique((clone $leadRange)->where('crm_leads.source', 'google_sheet')),
                'unassigned_leads' => $this->leadControlStats->topStats(clone $leadRange)['unassigned'],
                'overdue_follow_ups' => $followUps['overdue'],
                'pending_payments' => $finance['pending_payments'],
                'pending_esign_documents' => $esign['pending'],
                'signed_today' => $esign['signed_today'],
            ],
            'quick_actions' => [
                ['label' => 'Open WhatsApp Inbox', 'module' => 'whatsapp'],
                ['label' => 'Open Lead Control', 'module' => 'inquiries'],
                ['label' => 'Create Booking', 'module' => 'bookings'],
                ['label' => 'Create E-Sign', 'module' => 'esign'],
                ['label' => 'View Follow-ups', 'module' => 'inquiries'],
            ],
            'performance_trend' => $this->performanceTrend($now),
            'lead_sources' => $this->leadSourceBreakdown($range),
            'google_sheet_sync_health' => $googleSheetSyncHealth,
            'pipeline' => $this->pipeline($range),
            'agent_performance' => $this->agentPerformance($range, $now),
            'follow_up_command' => $followUps,
            'whatsapp_operations' => $whatsappOps,
            'lead_safety' => $safety,
            'finance_snapshot' => $finance,
            'booking_snapshot' => $booking,
            'esign_snapshot' => $esign,
            'upcoming' => $this->validBookingQuery()
                ->whereDate(
                    'departure_date',
                    '>=',
                    $today
                )
                ->orderBy('departure_date')
                ->limit(5)
                ->get(),
            'recent_payments' => $this->active('payments', 'payments')
                ->orderByDesc('payment_date')
                ->limit(5)
                ->get(),
        ];
    }

    public function audit(): array
    {
        $summary = $this->summary(['period' => 'today']);

        return [
            'today_leads_by_source' => $summary['lead_sources'],
            'unassigned_leads' => $summary['stats']['unassigned_leads'],
            'open_chats' => $summary['stats']['open_chats'],
            'pending_chats' => $summary['stats']['pending_chats'],
            'overdue_follow_ups' => $summary['stats']['overdue_follow_ups'],
            'pending_payments' => $summary['stats']['pending_payments'],
            'pending_e_sign' => $summary['stats']['pending_esign_documents'],
            'last_whatsapp_webhook' => $summary['whatsapp_operations']['last_webhook_at'],
            'last_meta_ads_import' => $summary['lead_safety']['meta_ads_last_import_at'],
            'last_google_sheet_import' => $summary['lead_safety']['google_sheet_last_import_at'],
            'warnings' => $summary['lead_safety']['warnings'],
        ];
    }

    private function performanceTrend(
        CarbonImmutable $now
    ): array {
        // PERFORMANCE_TREND_GROUPED_V1
        // Preserve the original seven-day London reporting range,
        // lead identity, booking eligibility and paid-value policy.
        $start = $now->subDays(6)->startOfDay();
        $end = $now->startOfDay()->addDay();

        $range = [
            'period' => 'last_7_days',
            'label' => 'Last 7 Days',
            'from' => $start,
            'to' => $end,
        ];

        $leadDate = $this->leadDateExpression();
        $identity = $this->leadIdentity->identityExpression();

        // Unique lead identity is counted independently each day.
        $dailyIdentities = $this->leadRangeQuery($range)
            ->selectRaw(
                "DATE({$leadDate}) AS report_day"
            )
            ->selectRaw(
                "{$identity} AS lead_identity"
            )
            ->groupBy('report_day', 'lead_identity');

        $leadTotals = DB::query()
            ->fromSub($dailyIdentities, 'daily_identities')
            ->select('report_day')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('report_day')
            ->get()
            ->pluck('total', 'report_day');

        $bookingDate = Schema::hasColumn(
            'bookings',
            'booking_date'
        )
            ? 'COALESCE(bookings.booking_date, DATE(bookings.created_at))'
            : 'DATE(bookings.created_at)';

        $bookingTotals = $this->bookingRangeQuery($range)
            ->selectRaw(
                "DATE({$bookingDate}) AS report_day"
            )
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('report_day')
            ->get()
            ->pluck('total', 'report_day');

        $paidValue = $this->paidValueExpression();

        $revenueTotals = $this->paymentRangeQuery($range)
            ->whereRaw(
                'LOWER(TRIM(COALESCE(payments.status, ""))) = ?',
                ['paid']
            )
            ->selectRaw(
                'DATE(payments.payment_date) AS report_day'
            )
            ->selectRaw(
                "COALESCE(SUM({$paidValue}), 0) AS total"
            )
            ->groupBy('report_day')
            ->get()
            ->pluck('total', 'report_day');

        return collect(range(6, 0))
            ->map(function (int $daysAgo) use (
                $now,
                $leadTotals,
                $bookingTotals,
                $revenueTotals
            ): array {
                $day = $now
                    ->subDays($daysAgo)
                    ->startOfDay();

                $date = $day->toDateString();

                return [
                    'date' => $date,
                    'label' => $day->format('D'),
                    'leads' => (int) ($leadTotals[$date] ?? 0),
                    'bookings' => (int) ($bookingTotals[$date] ?? 0),
                    'revenue' => (float) ($revenueTotals[$date] ?? 0),
                ];
            })
            ->values()
            ->all();
    }

    private function dateRange(array $filters, CarbonImmutable $now): array
    {
        $period = (string) ($filters['period'] ?? 'today');
        $fromInput = $filters['date_from'] ?? null;
        $toInput = $filters['date_to'] ?? null;

        if (filled($fromInput) || filled($toInput)) {
            $from = filled($fromInput) ? CarbonImmutable::parse((string) $fromInput)->startOfDay() : null;
            $to = filled($toInput) ? CarbonImmutable::parse((string) $toInput)->addDay()->startOfDay() : null;

            return [
                'period' => 'custom',
                'label' => 'Custom range',
                'from' => $from,
                'to' => $to,
            ];
        }

        $today = $now->startOfDay();

        return match ($period) {
            'yesterday' => ['period' => 'yesterday', 'label' => 'Yesterday', 'from' => $today->subDay(), 'to' => $today],
            'last_7_days' => ['period' => 'last_7_days', 'label' => 'Last 7 Days', 'from' => $today->subDays(6), 'to' => $today->addDay()],
            'this_month' => ['period' => 'this_month', 'label' => 'This Month', 'from' => $today->startOfMonth(), 'to' => $today->addDay()],
            'all' => ['period' => 'all', 'label' => 'All Time', 'from' => null, 'to' => null],
            default => ['period' => 'today', 'label' => 'Today', 'from' => $today, 'to' => $today->addDay()],
        };
    }

    private function leadRangeQuery(array $range): Builder
    {
        $query = $this->active('crm_leads', 'leads');
        $dateExpression = $this->leadDateExpression();

        if ($range['from']) {
            $query->whereRaw("{$dateExpression} >= ?", [$range['from']->toDateTimeString()]);
        }
        if ($range['to']) {
            $query->whereRaw("{$dateExpression} < ?", [$range['to']->toDateTimeString()]);
        }

        return $query;
    }

    private function leadControlRangeQuery(array $range): Builder
    {
        $filters = [
            'source' => 'all_separated',
            'period' => $range['period'] ?? 'today',
        ];

        if ($range['from'] || $range['to']) {
            $filters['date_from'] = $range['from']?->toDateString();
            $filters['date_to'] = $range['to']?->subSecond()->toDateString();
        }

        return $this->leadControlStats->baseQuery($filters, null, true);
    }

    private function bookingRangeQuery(
        array $range
    ): Builder {
        $query =
            $this->validBookingQuery();

        $dateExpression =
            Schema::hasColumn(
                'bookings',
                'booking_date'
            )
                ? 'COALESCE('
                    .'bookings.booking_date, '
                    .'DATE(bookings.created_at)'
                    .')'
                : 'DATE(bookings.created_at)';

        if ($range['from']) {
            $query->whereRaw(
                "{$dateExpression} >= ?",
                [
                    $range['from']
                        ->toDateString(),
                ]
            );
        }

        if ($range['to']) {
            $query->whereRaw(
                "{$dateExpression} < ?",
                [
                    $range['to']
                        ->toDateString(),
                ]
            );
        }

        return $query;
    }
    private function paymentRangeQuery(array $range): Builder
    {
        $query = $this->active('payments', 'payments');

        if ($range['from']) {
            $query->where('payment_date', '>=', $range['from']->toDateString());
        }
        if ($range['to']) {
            $query->where('payment_date', '<', $range['to']->toDateString());
        }

        return $query;
    }

    private function leadSourceBreakdown(array $range): array
    {
        $base = $this->leadRangeQuery($range);

        return [
            ['key' => 'whatsapp', 'label' => 'WhatsApp leads', 'count' => $this->leadIdentity->countUnique((clone $base)->whereIn('crm_leads.source', self::WHATSAPP_SOURCES))],
            ['key' => 'meta_ads', 'label' => 'Meta Ads leads', 'count' => $this->leadIdentity->countUnique((clone $base)->where('crm_leads.source', 'meta_ads'))],
            ['key' => 'google_sheet', 'label' => 'Google Sheet leads', 'count' => $this->leadIdentity->countUnique((clone $base)->where('crm_leads.source', 'google_sheet'))],
            ['key' => 'manual', 'label' => 'Manual leads', 'count' => $this->leadIdentity->countUnique((clone $base)->whereNotIn('crm_leads.source', array_merge(self::LIVE_LEAD_SOURCES, ['google_sheet'])))],
        ];
    }

    private function googleSheetSyncHealth(array $todayRange): array
    {
        $base = $this->active('crm_leads', 'leads')->where('crm_leads.source', 'google_sheet');
        $hasImportedAt = Schema::hasColumn('crm_leads', 'imported_at');
        $from = $todayRange['from']?->toDateTimeString();
        $to = $todayRange['to']?->toDateTimeString();

        $syncedToday = 0;
        $importedNewToday = 0;
        $updatedExistingToday = 0;

        if ($from && $to && $hasImportedAt) {
            $syncedToday = (int) (clone $base)
                ->where('crm_leads.imported_at', '>=', $from)
                ->where('crm_leads.imported_at', '<', $to)
                ->count();
            $importedNewToday = (int) (clone $base)
                ->where('crm_leads.imported_at', '>=', $from)
                ->where('crm_leads.imported_at', '<', $to)
                ->where('crm_leads.created_at', '>=', $from)
                ->where('crm_leads.created_at', '<', $to)
                ->count();
            $updatedExistingToday = max(0, $syncedToday - $importedNewToday);
        } elseif ($from && $to) {
            $importedNewToday = (int) (clone $base)
                ->where('crm_leads.created_at', '>=', $from)
                ->where('crm_leads.created_at', '<', $to)
                ->count();
        }

        $csvPath = storage_path('app/imports/google-sheet-leads.csv');
        $csvLastModifiedAt = is_file($csvPath) ? date('Y-m-d H:i:s', (int) filemtime($csvPath)) : null;

        return [
            'csv_last_modified_at' => $csvLastModifiedAt,
            'last_import_at' => $hasImportedAt ? (clone $base)->max('crm_leads.imported_at') : (clone $base)->max('crm_leads.updated_at'),
            'detected_rows' => is_file($csvPath) ? $this->countCsvDataRows($csvPath) : (int) (clone $base)->count(),
            'synced_today' => $syncedToday,
            'imported_new_today' => $importedNewToday,
            'updated_existing_today' => $updatedExistingToday,
            'skipped_rows' => 0,
            'today_google_leads_help' => 'Today Google Leads = leads whose inquiry date is today.',
            'synced_today_help' => 'Synced Today = Google Sheet rows refreshed/imported today.',
        ];
    }

    private function countCsvDataRows(string $path): int
    {
        $rows = 0;
        $file = new SplFileObject($path);

        while (! $file->eof()) {
            if (trim((string) $file->fgets()) !== '') {
                $rows++;
            }
        }

        return max(0, $rows - 1);
    }

    private function pipeline(array $range): array
    {
        $stages = ['New Lead', 'Qualified', 'Quoted', 'Payment Pending', 'Converted', 'Lost', 'Draft'];
        $rows = $this->leadRangeQuery($range)
            ->select('stage', DB::raw('count(*) as total'), DB::raw('sum(value) as value'))
            ->groupBy('stage')
            ->get()
            ->keyBy(fn ($row) => strtolower((string) ($row->stage ?: 'New Lead')));
        $total = max(1, (int) $this->leadRangeQuery($range)->count());

        return collect($stages)->map(function (string $stage) use ($rows, $total): array {
            $row = $rows->get(strtolower($stage));
            if (! $row && $stage === 'Converted') {
                $row = $rows->get('completed') ?: $rows->get('ticket issued');
            }
            $count = (int) ($row->total ?? 0);

            return [
                'stage' => $stage,
                'total' => $count,
                'value' => (float) ($row->value ?? 0),
                'percentage' => round(($count / $total) * 100, 1),
            ];
        })->all();
    }

    private function agentPerformance(array $range, CarbonImmutable $now): array
    {
        return DB::table('users')
            ->where('role', 'Agent')
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'Active'))
            ->where('name', 'not like', 'QA%')
            ->where('email', 'not like', 'qa.%')
            ->where('email', 'not like', '%@rrtravels.local')
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(function ($agent) use ($range, $now): array {
                $leads = $this->leadRangeQuery($range)->where('crm_leads.assigned_agent_id', $agent->id);
                $messages = Schema::hasTable('whatsapp_messages')
                    ? DB::table('whatsapp_messages')->where('created_by', $agent->id)
                    : null;
                if ($messages && $range['from']) {
                    $messages->where('created_at', '>=', $range['from']->toDateTimeString());
                }
                if ($messages && $range['to']) {
                    $messages->where('created_at', '<', $range['to']->toDateTimeString());
                }

                return [
                    'id' => (int) $agent->id,
                    'name' => $agent->name,
                    'role' => $agent->role,
                    'assigned_leads' => $this->leadIdentity->countUnique(clone $leads),
                    'handled_leads' => $this->leadIdentity->countUnique($this->handledLeads(clone $leads)),
                    'converted_bookings' => Schema::hasColumn('bookings', 'agent_name') ? $this->bookingRangeQuery($range)->where('agent_name', $agent->name)->count() : 0,
                    'pending_follow_ups' => $this->openLeads(clone $leads)->whereNotNull('follow_up_due_at')->count(),
                    'overdue_follow_ups' => $this->openLeads(clone $leads)->whereNotNull('follow_up_due_at')->where('follow_up_due_at', '<', $now->toDateTimeString())->count(),
                    'whatsapp_replies' => $messages ? (clone $messages)->whereIn('direction', ['outbound_admin', 'outbound_app'])->count() : 0,
                ];
            })
            ->sortByDesc(fn ($agent) => ($agent['converted_bookings'] * 5) + ($agent['handled_leads'] * 2) + $agent['whatsapp_replies'])
            ->values()
            ->take(8)
            ->all();
    }

    private function followUpStats(array $range, CarbonImmutable $now): array
    {
        $base = $this->leadRangeQuery($range);
        $open = $this->openLeads(clone $base);

        return [
            'total_assigned' => (clone $open)->whereNotNull('crm_leads.assigned_agent_id')->count(),
            'no_first_follow_up' => (clone $open)->whereNotNull('crm_leads.assigned_agent_id')->whereNull('crm_leads.first_response_at')->whereNull('crm_leads.last_agent_message_at')->count(),
            'waiting_customer' => (clone $open)->whereNotNull('crm_leads.last_agent_message_at')->where(fn ($q) => $q->whereNull('crm_leads.last_customer_message_at')->orWhereColumn('crm_leads.last_agent_message_at', '>', 'crm_leads.last_customer_message_at'))->count(),
            'agent_reply_pending' => (clone $open)->whereNotNull('crm_leads.last_customer_message_at')->where(fn ($q) => $q->whereNull('crm_leads.last_agent_message_at')->orWhereColumn('crm_leads.last_customer_message_at', '>', 'crm_leads.last_agent_message_at'))->count(),
            'overdue' => (clone $open)->whereNotNull('crm_leads.follow_up_due_at')->where('crm_leads.follow_up_due_at', '<', $now->toDateTimeString())->count(),
            'done_today' => (clone $base)->where(fn ($q) => $q->whereDate('crm_leads.last_handled_at', $now->toDateString())->orWhereDate('crm_leads.last_agent_message_at', $now->toDateString())->orWhereDate('crm_leads.closed_at', $now->toDateString()))->count(),
            'converted' => $this->convertedLeads(clone $base)->count(),
            'closed_lost' => $this->lostLeads(clone $base)->count(),
        ];
    }

    private function whatsappOperations(array $whatsappStats, CarbonImmutable $now): array
    {
        $lastWebhook = Schema::hasTable('whatsapp_webhook_events') ? DB::table('whatsapp_webhook_events')->max('created_at') : null;
        $lastMessage = Schema::hasTable('whatsapp_messages') ? DB::table('whatsapp_messages')->max('created_at') : null;
        $lastSync = Schema::hasTable('whatsapp_conversations') ? DB::table('whatsapp_conversations')->max('updated_at') : null;
        $active = $lastWebhook ? CarbonImmutable::parse($lastWebhook)->greaterThanOrEqualTo($now->subHours(6)) : false;

        return [
            'live_inbound_conversations' => $whatsappStats['live_conversations_count'] ?? 0,
            'unread_conversations' => $whatsappStats['unread_conversations'] ?? 0,
            'pending_chats' => $whatsappStats['pending_chats'] ?? 0,
            'imported_history_excluded' => $whatsappStats['imported_history_conversations_excluded'] ?? 0,
            'last_webhook_at' => $lastWebhook,
            'last_message_received_at' => $lastMessage,
            'last_sync_at' => $lastSync,
            'health' => $active ? 'Webhook Active' : 'Needs attention',
        ];
    }

    private function safetySnapshot(CarbonImmutable $now): array
    {
        $unlinked = Schema::hasTable('whatsapp_messages')
            ? DB::table('whatsapp_messages')
                ->join('whatsapp_conversations', 'whatsapp_messages.conversation_id', '=', 'whatsapp_conversations.id')
                ->where('whatsapp_messages.direction', 'inbound')
                ->whereNull('whatsapp_conversations.lead_id')
                ->distinct('whatsapp_conversations.id')
                ->count('whatsapp_conversations.id')
            : 0;
        $freshUnassigned = $this->openLeads($this->leadRangeQuery(['from' => $now->subDay(), 'to' => $now->addDay(), 'period' => 'last_24_hours']))
            ->whereNull('crm_leads.assigned_agent_id')
            ->count();
        $duplicates = Schema::hasColumn('crm_leads', 'normalized_phone')
            ? DB::table('crm_leads')->whereNotNull('normalized_phone')->select('normalized_phone', DB::raw('count(*) as total'))->groupBy('normalized_phone')->having('total', '>', 1)->count()
            : 0;
        $metaLast = Schema::hasColumn('crm_leads', 'imported_at') ? DB::table('crm_leads')->where('source', 'meta_ads')->max('imported_at') : DB::table('crm_leads')->where('source', 'meta_ads')->max('created_at');
        $sheetLast = Schema::hasColumn('crm_leads', 'imported_at') ? DB::table('crm_leads')->where('source', 'google_sheet')->max('imported_at') : DB::table('crm_leads')->where('source', 'google_sheet')->max('created_at');
        $warnings = [];
        if ($unlinked > 0) {
            $warnings[] = 'Unlinked WhatsApp conversations need lead sync.';
        }
        if ($freshUnassigned > 0) {
            $warnings[] = 'Fresh leads are waiting for assignment.';
        }
        if ($duplicates > 0) {
            $warnings[] = 'Duplicate phone groups need review.';
        }
        if (! $metaLast) {
            $warnings[] = 'Meta Ads import has not run yet.';
        }

        return [
            'unlinked_whatsapp_conversations' => $unlinked,
            'unassigned_fresh_leads' => $freshUnassigned,
            'duplicate_phone_groups' => $duplicates,
            'google_sheet_csv_freshness' => $sheetLast ? 'Tracked' : 'Not tracked yet',
            'meta_ads_last_import_at' => $metaLast,
            'google_sheet_last_import_at' => $sheetLast,
            'warnings' => $warnings,
        ];
    }

    private function financeSnapshot(
        array $todayRange,
        array $monthRange
    ): array {
        $paidValue =
            $this->paidValueExpression();

        $todayPayments =
            $this
                ->paymentRangeQuery(
                    $todayRange
                )
                ->whereRaw(
                    'LOWER(TRIM('
                    .'COALESCE('
                    .'payments.status, '
                    .'""'
                    .'))) = ?',
                    ['paid']
                );

        $monthPayments =
            $this
                ->paymentRangeQuery(
                    $monthRange
                )
                ->whereRaw(
                    'LOWER(TRIM('
                    .'COALESCE('
                    .'payments.status, '
                    .'""'
                    .'))) = ?',
                    ['paid']
                );

        $todayRevenue =
            (clone $todayPayments)
                ->selectRaw(
                    "COALESCE("
                    ."SUM({$paidValue}), "
                    ."0"
                    .") AS total"
                )
                ->value('total');

        $monthRevenue =
            (clone $monthPayments)
                ->selectRaw(
                    "COALESCE("
                    ."SUM({$paidValue}), "
                    ."0"
                    .") AS total"
                )
                ->value('total');

        $pending =
            $this->pendingPaymentsQuery();

        $pendingBalance =
            $this
                ->pendingPaymentBalanceExpression();

        $pendingAmount =
            (clone $pending)
                ->selectRaw(
                    "COALESCE("
                    ."SUM({$pendingBalance}), "
                    ."0"
                    .") AS total"
                )
                ->value('total');

        $pendingCount =
            (clone $pending)
                ->count('payments.id');

        $methods =
            (clone $todayPayments)
                ->select('payments.method')
                ->selectRaw(
                    "COALESCE("
                    ."SUM({$paidValue}), "
                    ."0"
                    .") AS total"
                )
                ->groupBy('payments.method')
                ->get()
                ->map(
                    fn ($row) => [
                        'method' =>
                            $row->method
                            ?: 'Other',

                        'total' =>
                            (float) $row->total,
                    ]
                )
                ->all();

        return [
            'today_revenue' =>
                (float) $todayRevenue,

            'this_month_revenue' =>
                (float) $monthRevenue,

            'pending_payments' =>
                round(
                    (float) $pendingAmount,
                    2
                ),

            'pending_payment_count' =>
                (int) $pendingCount,

            'pending_payment_basis' =>
                'Outstanding booking or '
                .'payment balance after '
                .'recorded payments. Paid '
                .'and zero-balance records '
                .'are excluded.',

            'recent_payments_count' =>
                (clone $todayPayments)
                    ->count(),

            'payment_methods' =>
                $methods,
        ];
    }
    private function bookingSnapshot(
        array $range,
        CarbonImmutable $now
    ): array {
        $bookings =
            $this->bookingRangeQuery(
                $range
            );

        $pendingReceipts = 0;

        if (
            Schema::hasTable(
                'booking_receipts'
            )
            && Schema::hasColumn(
                'booking_receipts',
                'status'
            )
        ) {
            $receiptQuery =
                DB::table(
                    'booking_receipts'
                )
                    ->whereRaw(
                        'LOWER(TRIM('
                        .'COALESCE('
                        .'booking_receipts.'
                        .'status, '
                        .'""'
                        .'))) = ?',
                        ['pending']
                    );

            if (
                Schema::hasColumn(
                    'booking_receipts',
                    'booking_id'
                )
                && Schema::hasTable(
                    'bookings'
                )
            ) {
                $receiptQuery
                    ->join(
                        'bookings',
                        'bookings.id',
                        '=',
                        'booking_receipts.'
                        .'booking_id'
                    )
                    ->whereRaw(
                        'TRIM(COALESCE('
                        .'bookings.status, '
                        .'""'
                        .')) <> ""'
                    )
                    ->whereNotIn(
                        DB::raw(
                            'LOWER(TRIM('
                            .'COALESCE('
                            .'bookings.status, '
                            .'""'
                            .')))'
                        ),
                        [
                            'inquiry',
                            'draft',
                            'deleted',
                            'archived',
                            'cancelled',
                            'canceled',
                            'voided',
                        ]
                    );

                if (
                    Schema::hasColumn(
                        'bookings',
                        'deleted_at'
                    )
                ) {
                    $receiptQuery
                        ->whereNull(
                            'bookings.deleted_at'
                        );
                }

                if (
                    Schema::hasColumn(
                        'bookings',
                        'archived_at'
                    )
                ) {
                    $receiptQuery
                        ->whereNull(
                            'bookings.archived_at'
                        );
                }
            }

            $pendingReceipts =
                (int) $receiptQuery->count(
                    'booking_receipts.id'
                );
        }

        $bookingBalance =
            'GREATEST('
            .'COALESCE('
            .'bookings.total_amount, '
            .'0'
            .') '
            .'- '
            .'COALESCE('
            .'bookings.paid_amount, '
            .'0'
            .'), '
            .'0'
            .')';

        return [
            'today_bookings' =>
                $this
                    ->bookingRangeQuery(
                        $this->dateRange(
                            ['period' => 'today'],
                            $now
                        )
                    )
                    ->count(),

            'selected_bookings' =>
                (clone $bookings)->count(),

            'upcoming_departures' =>
                $this
                    ->validBookingQuery()
                    ->whereDate(
                        'departure_date',
                        '>=',
                        $now->toDateString()
                    )
                    ->count(),

            'pending_receipts' =>
                $pendingReceipts,

            'invoices_generated' =>
                $this
                    ->active(
                        'payments',
                        'payments'
                    )
                    ->whereNotNull(
                        'invoice_no'
                    )
                    ->count(),

            'bookings_needing_payment' =>
                $this
                    ->validBookingQuery()
                    ->whereRaw(
                        "{$bookingBalance} > 0"
                    )
                    ->count(),

            'booking_count_basis' =>
                'Inquiry, draft, cancelled, '
                .'deleted and archived records '
                .'are excluded.',
        ];
    }
    private function esignSnapshot(
        array $todayRange
    ): array {
        if (
            ! Schema::hasTable(
                'esign_documents'
            )
        ) {
            return [
                'pending' => 0,
                'awaiting_signature' => 0,
                'expired' => 0,
                'draft' => 0,
                'email_sent' => 0,
                'email_failed' => 0,
                'signed_today' => 0,
                'resend_needed' => 0,
            ];
        }

        $now = CarbonImmutable::now(
            (string) config(
                'app.timezone',
                'Europe/London'
            )
        );

        $open =
            DB::table('esign_documents')
                ->whereNull('completed_at')
                ->whereNotIn(
                    DB::raw(
                        'LOWER(TRIM('
                        .'COALESCE(status, "")'
                        .'))'
                    ),
                    [
                        'completed',
                        'signed',
                        'voided',
                        'cancelled',
                        'canceled',
                        'deleted',
                    ]
                );

        $awaiting =
            (clone $open)
                ->whereIn(
                    DB::raw(
                        'LOWER(TRIM('
                        .'COALESCE(status, "")'
                        .'))'
                    ),
                    [
                        'sent',
                        'pending',
                    ]
                )
                ->where(
                    function ($query) use (
                        $now
                    ): void {
                        $query
                            ->whereNull(
                                'token_expires_at'
                            )
                            ->orWhere(
                                'token_expires_at',
                                '>=',
                                $now
                                    ->toDateTimeString()
                            );
                    }
                );

        $expired =
            (clone $open)
                ->whereIn(
                    DB::raw(
                        'LOWER(TRIM('
                        .'COALESCE(status, "")'
                        .'))'
                    ),
                    [
                        'sent',
                        'pending',
                    ]
                )
                ->whereNotNull(
                    'token_expires_at'
                )
                ->where(
                    'token_expires_at',
                    '<',
                    $now->toDateTimeString()
                );

        $drafts =
            (clone $open)
                ->whereRaw(
                    'LOWER(TRIM('
                    .'COALESCE(status, "")'
                    .')) = ?',
                    ['draft']
                );

        $errorColumn =
            Schema::hasColumn(
                'esign_documents',
                'last_email_error'
            )
                ? 'last_email_error'
                : (
                    Schema::hasColumn(
                        'esign_documents',
                        'error_message'
                    )
                        ? 'error_message'
                        : null
                );

        $emailFailed = 0;

        if ($errorColumn) {
            $emailFailed =
                (clone $open)
                    ->whereNotNull(
                        $errorColumn
                    )
                    ->whereRaw(
                        'TRIM(COALESCE('
                        .$errorColumn
                        .', "")) <> ""'
                    )
                    ->count();
        }

        $resendNeeded =
            (clone $expired)->count();

        if ($errorColumn) {
            $resendNeeded =
                (clone $open)
                    ->where(
                        function ($query) use (
                            $now,
                            $errorColumn
                        ): void {
                            $query
                                ->where(
                                    function (
                                        $expiredQuery
                                    ) use ($now): void {
                                        $expiredQuery
                                            ->whereNotNull(
                                                'token_expires_at'
                                            )
                                            ->where(
                                                'token_expires_at',
                                                '<',
                                                $now
                                                    ->toDateTimeString()
                                            );
                                    }
                                )
                                ->orWhere(
                                    function (
                                        $errorQuery
                                    ) use (
                                        $errorColumn
                                    ): void {
                                        $errorQuery
                                            ->whereNotNull(
                                                $errorColumn
                                            )
                                            ->whereRaw(
                                                'TRIM('
                                                .'COALESCE('
                                                .$errorColumn
                                                .', ""'
                                                .')) <> ""'
                                            );
                                    }
                                );
                        }
                    )
                    ->count();
        }

        $emailSent =
            Schema::hasColumn(
                'esign_documents',
                'email_sent_count'
            )
                ? DB::table(
                    'esign_documents'
                )
                    ->where(
                        'email_sent_count',
                        '>',
                        0
                    )
                    ->count()
                : DB::table(
                    'esign_documents'
                )
                    ->whereNotNull(
                        'sent_at'
                    )
                    ->count();

        $signedToday =
            DB::table('esign_documents')
                ->whereNotNull(
                    'completed_at'
                )
                ->where(
                    'completed_at',
                    '>=',
                    $todayRange['from']
                        ->toDateTimeString()
                )
                ->where(
                    'completed_at',
                    '<',
                    $todayRange['to']
                        ->toDateTimeString()
                )
                ->count();

        $awaitingCount =
            (clone $awaiting)->count();

        return [
            'pending' =>
                $awaitingCount,

            'awaiting_signature' =>
                $awaitingCount,

            'expired' =>
                (clone $expired)->count(),

            'draft' =>
                (clone $drafts)->count(),

            'email_sent' =>
                $emailSent,

            'email_failed' =>
                $emailFailed,

            'signed_today' =>
                $signedToday,

            'resend_needed' =>
                $resendNeeded,

            'pending_basis' =>
                'Only valid unexpired links '
                .'awaiting customer signature.',
        ];
    }

    private function validBookingQuery(): Builder
    {
        $query =
            $this->active(
                'bookings',
                'bookings'
            );

        if (
            Schema::hasColumn(
                'bookings',
                'status'
            )
        ) {
            $query
                ->whereRaw(
                    'TRIM(COALESCE('
                    .'bookings.status, '
                    .'""'
                    .')) <> ""'
                )
                ->whereNotIn(
                    DB::raw(
                        'LOWER(TRIM('
                        .'COALESCE('
                        .'bookings.status, '
                        .'""'
                        .')))'
                    ),
                    [
                        'inquiry',
                        'draft',
                        'deleted',
                        'archived',
                        'cancelled',
                        'canceled',
                        'voided',
                    ]
                );
        }

        return $query;
    }

    private function paidValueExpression(): string
    {
        if (
            Schema::hasColumn(
                'payments',
                'amount_paid'
            )
        ) {
            return 'CASE '
                .'WHEN COALESCE('
                .'payments.amount_paid, '
                .'0'
                .') > 0 '
                .'THEN payments.amount_paid '
                .'ELSE COALESCE('
                .'payments.amount, '
                .'0'
                .') '
                .'END';
        }

        return 'COALESCE('
            .'payments.amount, '
            .'0'
            .')';
    }

    private function pendingPaymentsQuery(): Builder
    {
        $query =
            $this->active(
                'payments',
                'payments'
            )
                ->whereIn(
                    DB::raw(
                        'LOWER(TRIM('
                        .'COALESCE('
                        .'payments.status, '
                        .'""'
                        .')))'
                    ),
                    [
                        'pending',
                        'partial',
                        'partially paid',
                        'payment pending',
                        'unpaid',
                        'due',
                    ]
                );

        if (
            Schema::hasTable('bookings')
            && Schema::hasColumn(
                'payments',
                'booking_id'
            )
        ) {
            $query->leftJoin(
                'bookings',
                'bookings.id',
                '=',
                'payments.booking_id'
            );
        }

        return $query->whereRaw(
            $this
                ->pendingPaymentBalanceExpression()
            .' > 0'
        );
    }

    private function pendingPaymentBalanceExpression(): string
    {
        $paymentBalance =
            'GREATEST('
            .'COALESCE('
            .'payments.amount, '
            .'0'
            .') '
            .'- '
            .'COALESCE('
            .'payments.amount_paid, '
            .'0'
            .'), '
            .'0'
            .')';

        if (
            ! Schema::hasTable('bookings')
            || ! Schema::hasColumn(
                'payments',
                'booking_id'
            )
        ) {
            return $paymentBalance;
        }

        $totalColumns = [];

        foreach (
            [
                'total_amount',
                'sale_price',
                'passenger_total',
                'visa_total_amount',
                'hotel_total_amount',
                'transport_total_amount',
            ] as $column
        ) {
            if (
                Schema::hasColumn(
                    'bookings',
                    $column
                )
            ) {
                $totalColumns[] =
                    'NULLIF('
                    .'bookings.'
                    .$column
                    .', 0)';
            }
        }

        $bookingTotal =
            $totalColumns !== []
                ? 'COALESCE('
                    .implode(
                        ', ',
                        $totalColumns
                    )
                    .', '
                    .'COALESCE('
                    .'payments.amount, '
                    .'0'
                    .')'
                    .')'
                : 'COALESCE('
                    .'payments.amount, '
                    .'0'
                    .')';

        $bookingPaid =
            Schema::hasColumn(
                'bookings',
                'paid_amount'
            )
                ? 'COALESCE('
                    .'bookings.paid_amount, '
                    .'0'
                    .')'
                : 'COALESCE('
                    .'payments.amount_paid, '
                    .'0'
                    .')';

        return 'CASE '
            .'WHEN bookings.id IS NOT NULL '
            .'THEN GREATEST('
            .$bookingTotal
            .' - '
            .$bookingPaid
            .', 0) '
            .'ELSE '
            .$paymentBalance
            .' END';
    }
    private function leadDateExpression(): string
    {
        return "CASE WHEN crm_leads.source IN ('google_sheet','meta_lead_form') THEN COALESCE(crm_leads.first_inquiry_at, crm_leads.created_at) ELSE COALESCE(crm_leads.first_inquiry_at, crm_leads.created_at) END";
    }

    private function openLeads(Builder $query): Builder
    {
        return $query
            ->where(fn ($q) => $q->whereNull('crm_leads.inquiry_status')->orWhereNotIn('crm_leads.inquiry_status', self::CLOSED_STATUSES))
            ->where(fn ($q) => $q->whereNull('crm_leads.close_status')->orWhereNotIn('crm_leads.close_status', self::CLOSED_STATUSES))
            ->where(fn ($q) => $q->whereNull('crm_leads.stage')->orWhereNotIn('crm_leads.stage', self::CLOSED_STATUSES));
    }

    private function handledLeads(Builder $query): Builder
    {
        return $query
            ->whereNotNull('crm_leads.assigned_agent_id')
            ->where(fn ($q) => $q
                ->whereNotNull('crm_leads.first_response_at')
                ->orWhereNotNull('crm_leads.last_agent_message_at')
                ->orWhereNotNull('crm_leads.handled_by')
                ->orWhereIn('crm_leads.inquiry_status', ['contacted', 'quoted', 'follow_up']));
    }

    private function convertedLeads(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereNotNull('crm_leads.booking_id')
            ->orWhere('crm_leads.close_status', 'converted')
            ->orWhere('crm_leads.inquiry_status', 'converted')
            ->orWhere('crm_leads.stage', 'converted'));
    }

    private function lostLeads(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereIn('crm_leads.close_status', ['lost', 'not_interested', 'not_qualified', 'draft', 'archived'])
            ->orWhereIn('crm_leads.inquiry_status', ['lost', 'not_interested', 'not_qualified', 'draft'])
            ->orWhereIn('crm_leads.stage', ['lost', 'not_qualified', 'draft', 'archived']));
    }

    private function active(string $table, string $resource): Builder
    {
        $query = DB::table($table)->whereNotExists(function ($query) use ($table, $resource): void {
            $query->selectRaw('1')->from('crm_drafts')
                ->whereColumn('crm_drafts.resource_id', $table.'.id')
                ->where('crm_drafts.resource_type', $resource)
                ->where('crm_drafts.lifecycle_status', 'draft');
        });

        if (Schema::hasColumn($table, 'deleted_at')) {
            $query->whereNull($table.'.deleted_at');
        }
        if (Schema::hasColumn($table, 'archived_at')) {
            $query->whereNull($table.'.archived_at');
        }
        if (Schema::hasColumn($table, 'status')) {
            $query->whereNotIn(DB::raw('LOWER(COALESCE('.$table.'.status, ""))'), ['draft', 'deleted', 'archived']);
        }

        if ($resource === 'payments') {
            $query->whereNotExists(function ($bookingQuery) use ($table): void {
                $bookingQuery->selectRaw('1')
                    ->from('bookings')
                    ->where(function ($match) use ($table): void {
                        if (Schema::hasColumn($table, 'booking_id')) {
                            $match->whereColumn('bookings.id', $table.'.booking_id');
                        }
                        if (Schema::hasColumn($table, 'booking_no')) {
                            $match->orWhereColumn('bookings.booking_no', $table.'.booking_no');
                        }
                    })
                    ->where(function ($archived): void {
                        if (Schema::hasColumn('bookings', 'deleted_at')) {
                            $archived->orWhereNotNull('bookings.deleted_at');
                        }
                        if (Schema::hasColumn('bookings', 'archived_at')) {
                            $archived->orWhereNotNull('bookings.archived_at');
                        }
                        if (Schema::hasColumn('bookings', 'status')) {
                            $archived->orWhereIn(DB::raw('LOWER(COALESCE(bookings.status, ""))'), ['draft', 'deleted', 'archived']);
                        }
                    });
            });
        }

        return $query;
    }
}
