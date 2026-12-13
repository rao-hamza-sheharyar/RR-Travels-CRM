<?php

namespace App\Console\Commands;

use App\Services\MetaAdsSheetImportService;
use Illuminate\Console\Command;
use Throwable;

class ImportMetaAdsSheets extends Command
{
    protected $signature = 'inquiries:import-meta-ads-sheets {--tab=* : Import only one or more configured tab names}';
    protected $description = 'Import raw Meta/Facebook/Instagram ads leads from the Harare Leads - RR Google Sheet tabs';

    public function handle(MetaAdsSheetImportService $importer): int
    {
        try {
            $configuredTabs = (array) config('meta_ads_sheets.tabs', []);
            $requestedTabs = (array) $this->option('tab');
            $tabs = $requestedTabs === []
                ? $configuredTabs
                : array_intersect_key($configuredTabs, array_flip($requestedTabs));

            if ($requestedTabs !== [] && $tabs === []) {
                $this->error('None of the requested tabs are configured.');
                return self::FAILURE;
            }

            $stats = $importer->import($tabs);
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());
            return self::FAILURE;
        }

        foreach ([
            'tabs_processed',
            'rows_total',
            'leads_detected',
            'imported_new',
            'updated_existing',
            'skipped_missing_phone',
            'skipped_missing_name',
            'skipped_invalid_date',
            'skipped_invalid_csv',
            'skipped_duplicates',
            'errors',
        ] as $key) {
            $this->line($key.': '.(int) ($stats[$key] ?? 0));
        }

        $this->line('per_tab_counts:');
        foreach (($stats['per_tab_counts'] ?? []) as $tab => $tabStats) {
            $this->line($tab.': '.json_encode($tabStats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        if (($stats['sample_skipped_rows'] ?? []) !== []) {
            $this->line('sample_skipped_rows:');
            foreach ($stats['sample_skipped_rows'] as $sample) {
                $this->line(json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }

        return (int) ($stats['errors'] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
