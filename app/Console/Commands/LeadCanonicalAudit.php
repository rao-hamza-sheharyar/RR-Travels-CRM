<?php

namespace App\Console\Commands;

use App\Services\LeadControlStatsService;
use App\Services\LeadIdentityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LeadCanonicalAudit extends Command
{
    protected $signature = 'leads:canonical-audit {--date=}';
    protected $description = 'Audit raw lead rows against canonical unique lead identities.';

    public function handle(LeadIdentityService $identity, LeadControlStatsService $leadControlStats): int
    {
        $date = (string) ($this->option('date') ?: '');
        $date = $date === 'today' ? now()->toDateString() : $date;

        $base = DB::table('crm_leads');
        if ($date !== '') {
            $base->whereRaw('DATE('.$leadControlStats->effectiveDateExpression().') = ?', [$date]);
        }

        $whatsappMeta = (clone $base)
            ->whereNotNull('normalized_phone')
            ->where('normalized_phone', '!=', '')
            ->select('normalized_phone')
            ->groupBy('normalized_phone')
            ->havingRaw("SUM(CASE WHEN source IN ('whatsapp','whatsapp_campaign_response') THEN 1 ELSE 0 END) > 0")
            ->havingRaw("SUM(CASE WHEN source IN ('meta_ads','google_sheet','meta_lead_form') THEN 1 ELSE 0 END) > 0")
            ->count();

        $this->info('date: '.($date ?: 'all'));
        $this->info('raw_lead_rows: '.(clone $base)->count());
        $this->info('unique_lead_count: '.$identity->countUnique(clone $base));
        $this->info('duplicate_phone_groups: '.$identity->duplicatePhoneGroups($date ?: null, 100000)->count());
        $this->info('whatsapp_plus_meta_google_linked: '.$whatsappMeta);
        $this->info('unassigned_unique_leads: '.$identity->countUnique((clone $base)->whereNull('assigned_agent_id')));

        $examples = $identity->duplicatePhoneGroups($date ?: null, 10)
            ->map(fn ($row) => [(string) $row->normalized_phone, (int) $row->raw_rows, (string) $row->sources])
            ->all();
        if ($examples) {
            $this->table(['normalized_phone', 'raw_rows', 'sources'], $examples);
        }

        return self::SUCCESS;
    }
}
