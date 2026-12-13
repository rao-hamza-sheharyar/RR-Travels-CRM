<?php

namespace App\Console\Commands;

use App\Services\TawafGoogleSheetService;
use App\Services\TawafSheetSyncWorker;
use Illuminate\Console\Command;
use Throwable;

class SyncTawafEnquiries extends Command
{
    protected $signature =
        'tawaf:sync-enquiries {--limit=5}';

    protected $description =
        'Synchronize independent Tawaf enquiries to Google Sheets';

    public function handle(
        TawafSheetSyncWorker $worker
    ): int {
        if (
            !config('tawaf.enabled') ||
            !config('tawaf.sheet_sync_enabled')
        ) {
            $this->info('TAWAF_SYNC_DISABLED');

            return self::SUCCESS;
        }

        $limit = filter_var(
            $this->option('limit'),
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 20,
                ],
            ]
        );

        if ($limit === false) {
            $this->error('Invalid batch limit');

            return self::FAILURE;
        }

        try {
            $service = new TawafGoogleSheetService(
                (string) config(
                    'tawaf.google_service_account_json'
                ),
                (string) config('tawaf.google_sheet_id'),
                (string) config('tawaf.google_sheet_tab')
            );

            $stats = $worker->run(
                fn ($lead) => $service->sync($lead),

                '/root/tawaf-google-auth/worker.lock',

                $limit
            );

            foreach ($stats as $key => $value) {
                $this->line(
                    strtoupper($key).'='.
                    (is_bool($value)
                        ? ($value ? 'YES' : 'NO')
                        : $value)
                );
            }

            return $stats['retry_scheduled'] > 0
                ? self::FAILURE
                : self::SUCCESS;

        } catch (Throwable $exception) {
            $this->error('TAWAF_SYNC_FAILED');

            return self::FAILURE;
        }
    }
}
