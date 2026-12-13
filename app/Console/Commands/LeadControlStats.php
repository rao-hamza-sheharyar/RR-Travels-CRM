<?php

namespace App\Console\Commands;

use App\Services\LeadControlStatsService;
use Illuminate\Console\Command;

class LeadControlStats extends Command
{
    protected $signature = 'inquiries:lead-control-stats {--range=today : today, yesterday, last_7_days, older, all} {--source=all : all, whatsapp, meta_ads, legacy_archive, all_combined} {--agent_id=} {--status=} {--date_from=} {--date_to=}';
    protected $description = 'Print auditable Lead Control metrics using the same live filters as the CRM UI';

    public function handle(LeadControlStatsService $stats): int
    {
        $source = (string) $this->option('source');
        $filters = [
            'period' => (string) $this->option('range'),
            'source' => $source === 'all' ? 'all_separated' : $source,
            'agent_id' => $this->option('agent_id'),
            'status' => $this->option('status'),
            'date_from' => $this->option('date_from'),
            'date_to' => $this->option('date_to'),
        ];
        $base = $stats->baseQuery($filters);
        $top = $stats->topStats(clone $base);
        $followUps = $stats->followUpStats(clone $base);
        $samples = $stats->bucketSamples(clone $base);

        $this->line('filters_applied: '.json_encode($filters, JSON_UNESCAPED_SLASHES));
        $this->line('effective_date_logic: '.$stats->effectiveDateExpression());

        foreach ([
            'today_whatsapp',
            'today_meta_ads',
            'new',
            'unassigned',
            'pending',
            'handled',
            'converted',
            'lost_draft',
        ] as $key) {
            $this->line($key.': '.(int) ($top[$key] ?? 0));
        }

        $this->line('followup_stats:');
        foreach ($followUps as $key => $value) {
            $this->line($key.': '.(int) $value);
        }

        $this->line('sample_lead_ids:');
        foreach ($samples as $bucket => $ids) {
            $this->line($bucket.': '.implode(',', $ids));
        }

        return self::SUCCESS;
    }
}
