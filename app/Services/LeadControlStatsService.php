<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeadControlStatsService
{
    private const LIVE_SOURCES = ['whatsapp', 'whatsapp_campaign_response', 'meta_ads'];
    private const WHATSAPP_SOURCES = ['whatsapp', 'whatsapp_campaign_response'];
    private const CLOSED_STATUSES = ['converted', 'lost', 'draft', 'not_interested', 'invalid', 'duplicate', 'closed'];

    public function __construct(private LeadIdentityService $leadIdentity) {}

    public function baseQuery(array $filters = [], ?int $viewerId = null, bool $canViewAll = true): Builder
    {
        $query = DB::table('crm_leads');

        if (! $canViewAll && $viewerId) {
            $query->where('crm_leads.assigned_agent_id', $viewerId);
        }

        $this->applySourceFilter($query, (string) ($filters['source'] ?? 'all_separated'));

        // EXCLUDE_HISTORY_ONLY_WHATSAPP_V1
        if (
            ($filters[
                'exclude_history_only_whatsapp'
            ] ?? false) === true
        ) {
            $this
                ->excludeHistoryOnlyWhatsappLeads(
                    $query
                );
        }
        $this->applyDateFilter($query, (string) ($filters['period'] ?? 'today'), $filters['date_from'] ?? null, $filters['date_to'] ?? null);

        if (filled($filters['status'] ?? null)) {
            $query->where('crm_leads.inquiry_status', $filters['status']);
        } else {
            $this->excludeDraftArchivedStatus($query);
        }

        if (filled($filters['agent_id'] ?? null)) {
            $query->where('crm_leads.assigned_agent_id', (int) $filters['agent_id']);
        }

        if (filled($filters['q'] ?? null)) {
            $term = '%'.$filters['q'].'%';
            $query->where(fn ($sub) => $sub
                ->where('crm_leads.name', 'like', $term)
                ->orWhere('crm_leads.phone', 'like', $term)
                ->orWhere('crm_leads.email', 'like', $term)
                ->orWhere('crm_leads.latest_message', 'like', $term));
        }

        $this->excludeDeletedAndArchived($query);

        // CURRENT_LIVE_WHATSAPP_FILTER_V1
        if (
            ($filters[
                'current_live_whatsapp_only'
            ] ?? false) === true
        ) {
            $this->keepCurrentLiveWhatsappLeads(
                $query
            );
        }

        return $query;
    }

    public function topStats(Builder $base): array
    {
        return [
            'today_whatsapp' => $this->leadIdentity->countUnique($this->whereSourceMember(clone $base, self::WHATSAPP_SOURCES)),
            'today_meta_ads' => $this->leadIdentity->countUnique($this->whereSourceMember(clone $base, ['meta_ads'])),
            'today_imported' => $this->leadIdentity->countUnique($this->whereSourceMember(clone $base, ['meta_ads'])),
            'new' => $this->leadIdentity->countUnique(clone $base),
            'unassigned' => $this->leadIdentity->countUnique($this->open((clone $base))->whereNull('crm_leads.assigned_agent_id')),
            'pending' => $this->leadIdentity->countUnique($this->pending((clone $base))),
            'handled' => $this->leadIdentity->countUnique($this->handled((clone $base))),
            'converted' => $this->leadIdentity->countUnique($this->converted((clone $base))),
            'lost_draft' => $this->leadIdentity->countUnique($this->lostDraft((clone $base))),
        ];
    }

    // FOLLOWUP_TRUTH_METRICS_V2
    public function followUpStats(
        Builder $base
    ): array {
        // All Follow-up Command Center metrics
        // use exactly the assigned-lead scope.
        $assigned = (clone $base)
            ->whereNotNull(
                'crm_leads.assigned_agent_id'
            );

        $openAssigned =
            $this->open(clone $assigned);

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

        $doneToday =
            (clone $assigned)
                ->where(
                    function ($query) use (
                        $today,
                        $tomorrow
                    ): void {
                        $query
                            ->where(
                                function (
                                    $handled
                                ) use (
                                    $today,
                                    $tomorrow
                                ): void {
                                    $handled
                                        ->where(
                                            'crm_leads.last_handled_at',
                                            '>=',
                                            $today
                                        )
                                        ->where(
                                            'crm_leads.last_handled_at',
                                            '<',
                                            $tomorrow
                                        );
                                }
                            )
                            ->orWhere(
                                function (
                                    $message
                                ) use (
                                    $today,
                                    $tomorrow
                                ): void {
                                    $message
                                        ->where(
                                            'crm_leads.last_agent_message_at',
                                            '>=',
                                            $today
                                        )
                                        ->where(
                                            'crm_leads.last_agent_message_at',
                                            '<',
                                            $tomorrow
                                        );
                                }
                            )
                            ->orWhere(
                                function (
                                    $closed
                                ) use (
                                    $today,
                                    $tomorrow
                                ): void {
                                    $closed
                                        ->where(
                                            'crm_leads.closed_at',
                                            '>=',
                                            $today
                                        )
                                        ->where(
                                            'crm_leads.closed_at',
                                            '<',
                                            $tomorrow
                                        );
                                }
                            );
                    }
                );

        return [
            // All assigned records inside the
            // currently selected period/filter.
            'total_assigned' =>
                $this->leadIdentity
                    ->countUnique(
                        clone $assigned
                    ),

            'no_first_follow_up' =>
                $this->leadIdentity
                    ->countUnique(
                        (clone $openAssigned)
                            ->whereNull(
                                'crm_leads.first_response_at'
                            )
                            ->whereNull(
                                'crm_leads.last_agent_message_at'
                            )
                    ),

            // Agent sent the latest message and
            // the customer has not replied after it.
            'waiting_customer' =>
                $this->leadIdentity
                    ->countUnique(
                        (clone $openAssigned)
                            ->whereNotNull(
                                'crm_leads.last_agent_message_at'
                            )
                            ->where(
                                function (
                                    $query
                                ): void {
                                    $query
                                        ->whereNull(
                                            'crm_leads.last_customer_message_at'
                                        )
                                        ->orWhereColumn(
                                            'crm_leads.last_agent_message_at',
                                            '>=',
                                            'crm_leads.last_customer_message_at'
                                        );
                                }
                            )
                    ),

            // Customer sent the latest message and
            // no later agent reply exists.
            'agent_reply_pending' =>
                $this->leadIdentity
                    ->countUnique(
                        (clone $openAssigned)
                            ->whereNotNull(
                                'crm_leads.last_customer_message_at'
                            )
                            ->where(
                                function (
                                    $query
                                ): void {
                                    $query
                                        ->whereNull(
                                            'crm_leads.last_agent_message_at'
                                        )
                                        ->orWhereColumn(
                                            'crm_leads.last_customer_message_at',
                                            '>',
                                            'crm_leads.last_agent_message_at'
                                        );
                                }
                            )
                    ),

            'overdue' =>
                $this->leadIdentity
                    ->countUnique(
                        (clone $openAssigned)
                            ->whereNotNull(
                                'crm_leads.follow_up_due_at'
                            )
                            ->where(
                                'crm_leads.follow_up_due_at',
                                '<',
                                $now
                            )
                    ),

            'converted' =>
                $this->leadIdentity
                    ->countUnique(
                        $this->converted(
                            clone $assigned
                        )
                    ),

            'closed_lost' =>
                $this->leadIdentity
                    ->countUnique(
                        $this->lostDraft(
                            clone $assigned
                        )
                    ),

            'done_today' =>
                $this->leadIdentity
                    ->countUnique(
                        $doneToday
                    ),

            'scope_label' =>
                'Assigned leads only',

            'reporting_timezone' =>
                $timezone,
        ];
    }

    public function bucketSamples(Builder $base): array
    {
        return [
            'today_whatsapp' => $this->ids($this->whereSourceMember(clone $base, self::WHATSAPP_SOURCES)),
            'today_meta_ads' => $this->ids($this->whereSourceMember(clone $base, ['meta_ads'])),
            'new_leads' => $this->ids(clone $base),
            'unassigned' => $this->ids($this->open((clone $base))->whereNull('crm_leads.assigned_agent_id')),
            'pending' => $this->ids($this->pending(clone $base)),
            'handled' => $this->ids($this->handled(clone $base)),
            'converted' => $this->ids($this->converted(clone $base)),
            'lost_draft' => $this->ids($this->lostDraft(clone $base)),
        ];
    }

    public function effectiveDateExpression(): string
    {
        return "CASE WHEN crm_leads.source IN ('google_sheet','meta_lead_form') THEN COALESCE(crm_leads.first_inquiry_at, crm_leads.created_at) ELSE COALESCE(crm_leads.first_inquiry_at, crm_leads.created_at) END";
    }

    public function applySourceFilter(Builder $query, string $source): Builder
    {
        return match ($source) {
            'whatsapp', 'whatsapp_group' => $this->whereSourceMember($query, self::WHATSAPP_SOURCES),
            'meta_ads' => $this->whereSourceMember($query, ['meta_ads']),
            'legacy_archive' => $query->whereNotIn('crm_leads.source', self::LIVE_SOURCES),
            'all_combined' => $query,
            default => $this->whereSourceMember($query, self::LIVE_SOURCES),
        };
    }

    public function applyDateFilter(Builder $query, string $period, mixed $dateFrom = null, mixed $dateTo = null): Builder
    {
        $dateExpression = $this->effectiveDateExpression();

        if (filled($dateFrom)) {
            $query->whereRaw("DATE({$dateExpression}) >= ?", [$dateFrom]);
        }

        if (filled($dateTo)) {
            $query->whereRaw("DATE({$dateExpression}) <= ?", [$dateTo]);
        }

        if (filled($dateFrom) || filled($dateTo)) {
            return $query;
        }

        $today = now()->startOfDay();
        $tomorrow = $today->copy()->addDay();

        return match ($period) {
            'yesterday' => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today->copy()->subDay(), $today]),
            'last_7_days' => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today->copy()->subDays(6), $tomorrow]),
            'older' => $query->whereRaw("{$dateExpression} < ?", [$today->copy()->subDays(6)]),
            'all' => $query,
            default => $query->whereRaw("{$dateExpression} >= ? AND {$dateExpression} < ?", [$today, $tomorrow]),
        };
    }

    private function whereSourceMember(Builder $query, array $sources): Builder
    {
        return $query->where(function ($sourceQuery) use ($sources): void {
            $sourceQuery->whereIn('crm_leads.source', $sources);
            if (Schema::hasColumn('crm_leads', 'source_badges')) {
                foreach ($sources as $source) {
                    $sourceQuery->orWhere('crm_leads.source_badges', 'like', '%"'.$source.'"%');
                }
            }
        });
    }
    private function open(Builder $query): Builder
    {
        return $query
            ->where(fn ($q) => $q->whereNull('crm_leads.inquiry_status')->orWhereNotIn('crm_leads.inquiry_status', self::CLOSED_STATUSES))
            ->where(fn ($q) => $q->whereNull('crm_leads.close_status')->orWhereNotIn('crm_leads.close_status', self::CLOSED_STATUSES))
            ->where(fn ($q) => $q->whereNull('crm_leads.stage')->orWhereNotIn('crm_leads.stage', ['converted', 'lost', 'draft', 'closed']));
    }

    private function pending(Builder $query): Builder
    {
        return $this->open($query)->where(fn ($q) => $q
            ->whereNull('crm_leads.assigned_agent_id')
            ->orWhereNull('crm_leads.first_response_at')
            ->orWhereIn('crm_leads.follow_up_status', ['pending', 'overdue', 'agent_reply_pending']));
    }

    private function handled(Builder $query): Builder
    {
        return $query
            ->whereNotNull('crm_leads.assigned_agent_id')
            ->where(fn ($q) => $q
                ->whereNotNull('crm_leads.first_response_at')
                ->orWhereNotNull('crm_leads.last_agent_message_at')
                ->orWhereNotNull('crm_leads.handled_by')
                ->orWhereIn('crm_leads.inquiry_status', ['contacted', 'quoted', 'follow_up']));
    }

    private function converted(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereNotNull('crm_leads.booking_id')
            ->orWhere('crm_leads.close_status', 'converted')
            ->orWhere('crm_leads.inquiry_status', 'converted')
            ->orWhere('crm_leads.stage', 'converted'));
    }

    private function lostDraft(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereIn('crm_leads.close_status', ['lost', 'not_interested', 'not_qualified', 'draft', 'archived'])
            ->orWhereIn('crm_leads.inquiry_status', ['lost', 'not_interested', 'not_qualified', 'draft'])
            ->orWhereIn('crm_leads.stage', ['lost', 'not_qualified', 'draft', 'archived']));
    }


    /**
     * Remove imported WhatsApp archive-only
     * records from operational lead queues.
     *
     * A mixed conversation is preserved when
     * it contains any genuine live message.
     */
    private function excludeHistoryOnlyWhatsappLeads(
        Builder $query
    ): void {
        if (
            ! Schema::hasTable(
                'whatsapp_conversations'
            )
            || ! Schema::hasTable(
                'whatsapp_messages'
            )
            || ! Schema::hasColumn(
                'crm_leads',
                'whatsapp_conversation_id'
            )
        ) {
            return;
        }

        $query->where(
            function (
                Builder $leadScope
            ): void {
                // Only primary WhatsApp leads can
                // be removed by this rule.
                $leadScope
                    ->whereNull(
                        'crm_leads.source'
                    )
                    ->orWhereNotIn(
                        'crm_leads.source',
                        [
                            'whatsapp',
                            'whatsapp_campaign_response',
                        ]
                    )
                    ->orWhereNotExists(
                        function (
                            Builder $historyConversation
                        ): void {
                            $historyConversation
                                ->selectRaw('1')
                                ->from(
                                    'whatsapp_conversations '
                                    .'as history_conversations'
                                )
                                ->where(
                                    function (
                                        Builder $link
                                    ): void {
                                        $link
                                            ->whereColumn(
                                                'history_conversations.id',
                                                'crm_leads.'
                                                .'whatsapp_conversation_id'
                                            )
                                            ->orWhereColumn(
                                                'history_conversations.lead_id',
                                                'crm_leads.id'
                                            );
                                    }
                                )
                                ->whereExists(
                                    function (
                                        Builder $history
                                    ): void {
                                        $history
                                            ->selectRaw('1')
                                            ->from(
                                                'whatsapp_messages '
                                                .'as history_messages'
                                            )
                                            ->whereColumn(
                                                'history_messages.'
                                                .'conversation_id',
                                                'history_conversations.id'
                                            )
                                            ->where(
                                                'history_messages.'
                                                .'payload->source',
                                                'history'
                                            );
                                    }
                                )
                                ->whereNotExists(
                                    function (
                                        Builder $live
                                    ): void {
                                        $live
                                            ->selectRaw('1')
                                            ->from(
                                                'whatsapp_messages '
                                                .'as live_messages'
                                            )
                                            ->whereColumn(
                                                'live_messages.'
                                                .'conversation_id',
                                                'history_conversations.id'
                                            )
                                            ->where(
                                                function (
                                                    Builder $source
                                                ): void {
                                                    $source
                                                        ->whereNull(
                                                            'live_messages.'
                                                            .'payload->source'
                                                        )
                                                        ->orWhere(
                                                            'live_messages.'
                                                            .'payload->source',
                                                            '!=',
                                                            'history'
                                                        );
                                                }
                                            );
                                    }
                                );
                        }
                    );
            }
        );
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

    private function excludeDraftArchivedStatus(Builder $query): void
    {
        $excluded = ['draft', 'archived', 'deleted'];

        $query
            ->where(fn ($q) => $q->whereNull('crm_leads.inquiry_status')->orWhereNotIn('crm_leads.inquiry_status', $excluded))
            ->where(fn ($q) => $q->whereNull('crm_leads.close_status')->orWhereNotIn('crm_leads.close_status', $excluded))
            ->where(fn ($q) => $q->whereNull('crm_leads.stage')->orWhereNotIn('crm_leads.stage', $excluded));
    }

    private function ids(Builder $query): array
    {
        return $query->orderByDesc('crm_leads.id')->limit(10)->pluck('crm_leads.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Operational WhatsApp cutover:
     * 23 July 2026, Europe/London.
     *
     * Primary WhatsApp leads must have at least
     * one genuine non-history message on or after
     * this cutover to appear in Lead Control or
     * Follow-up Command Center.
     */
    private function keepCurrentLiveWhatsappLeads(
        Builder $query
    ): void {
        if (
            ! Schema::hasTable(
                'whatsapp_conversations'
            )
            || ! Schema::hasTable(
                'whatsapp_messages'
            )
        ) {
            return;
        }

        $conversationHasId =
            Schema::hasColumn(
                'whatsapp_conversations',
                'id'
            );

        $conversationHasLeadId =
            Schema::hasColumn(
                'whatsapp_conversations',
                'lead_id'
            );

        $leadHasConversationId =
            Schema::hasColumn(
                'crm_leads',
                'whatsapp_conversation_id'
            );

        if (
            ! $conversationHasId
            || (
                ! $conversationHasLeadId
                && ! $leadHasConversationId
            )
        ) {
            return;
        }

        $timestampColumns = [];

        foreach (
            [
                'whatsapp_timestamp',
                'sent_at',
                'created_at',
            ] as $column
        ) {
            if (
                Schema::hasColumn(
                    'whatsapp_messages',
                    $column
                )
            ) {
                $timestampColumns[] =
                    'current_messages.'
                    .$column;
            }
        }

        if ($timestampColumns === []) {
            return;
        }

        $messageTimestamp =
            'COALESCE('
            .implode(
                ', ',
                $timestampColumns
            )
            .')';

        $hasPayload =
            Schema::hasColumn(
                'whatsapp_messages',
                'payload'
            );

        $cutoff =
            '2026-07-23 00:00:00';

        $query->where(
            function (
                Builder $leadScope
            ) use (
                $conversationHasLeadId,
                $leadHasConversationId,
                $messageTimestamp,
                $hasPayload,
                $cutoff
            ): void {
                // Meta Ads, manual and every
                // non-WhatsApp source remain
                // completely unaffected.
                $leadScope
                    // A real Meta submission remains visible even
                    // when its original contact is WhatsApp.
                    ->where(function (Builder $metaLead): void {
                        $metaLead
                            ->where(
                                'crm_leads.source_record_id',
                                'like',
                                'meta_ads:%'
                            )
                            ->where(
                                'crm_leads.source_badges',
                                'like',
                                '%"meta_ads"%'
                            );
                    })
                    ->orWhere(
                        function (
                            Builder $notWhatsapp
                        ): void {
                            $notWhatsapp
                                ->whereNull(
                                    'crm_leads.source'
                                )
                                ->orWhereNotIn(
                                    'crm_leads.source',
                                    [
                                        'whatsapp',
                                        'whatsapp_campaign_response',
                                    ]
                                );
                        }
                    )
                    ->orWhereExists(
                        function (
                            Builder $conversation
                        ) use (
                            $conversationHasLeadId,
                            $leadHasConversationId,
                            $messageTimestamp,
                            $hasPayload,
                            $cutoff
                        ): void {
                            $conversation
                                ->selectRaw('1')
                                ->from(
                                    'whatsapp_conversations '
                                    .'as current_conversations'
                                )
                                ->where(
                                    function (
                                        Builder $link
                                    ) use (
                                        $conversationHasLeadId,
                                        $leadHasConversationId
                                    ): void {
                                        $linkAdded = false;

                                        if (
                                            $leadHasConversationId
                                        ) {
                                            $link->whereColumn(
                                                'current_conversations.id',
                                                'crm_leads.'
                                                .'whatsapp_conversation_id'
                                            );

                                            $linkAdded = true;
                                        }

                                        if (
                                            $conversationHasLeadId
                                        ) {
                                            if ($linkAdded) {
                                                $link->orWhereColumn(
                                                    'current_conversations.'
                                                    .'lead_id',
                                                    'crm_leads.id'
                                                );
                                            } else {
                                                $link->whereColumn(
                                                    'current_conversations.'
                                                    .'lead_id',
                                                    'crm_leads.id'
                                                );
                                            }
                                        }
                                    }
                                )
                                ->whereExists(
                                    function (
                                        Builder $message
                                    ) use (
                                        $messageTimestamp,
                                        $hasPayload,
                                        $cutoff
                                    ): void {
                                        $message
                                            ->selectRaw('1')
                                            ->from(
                                                'whatsapp_messages '
                                                .'as current_messages'
                                            )
                                            ->whereColumn(
                                                'current_messages.'
                                                .'conversation_id',
                                                'current_conversations.id'
                                            );

                                        if ($hasPayload) {
                                            $message->where(
                                                function (
                                                    Builder $source
                                                ): void {
                                                    $source
                                                        ->whereNull(
                                                            'current_messages.'
                                                            .'payload->source'
                                                        )
                                                        ->orWhere(
                                                            'current_messages.'
                                                            .'payload->source',
                                                            '!=',
                                                            'history'
                                                        );
                                                }
                                            );
                                        }

                                        $message->whereRaw(
                                            $messageTimestamp
                                            .' >= ?',
                                            [$cutoff]
                                        );
                                    }
                                );
                        }
                    );
            }
        );
    }

}


