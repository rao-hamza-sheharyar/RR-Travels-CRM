<?php

namespace App\Console\Commands;

use App\Services\GoogleSheetLeadSyncService;
use Illuminate\Console\Command;
use Throwable;

class SyncGoogleSheetInquiries extends Command
{
    protected $signature = 'inquiries:sync-google-sheet {--url= : Override configured Google Sheet CSV URL} {--source= : google_sheet or meta_lead_form}';
    protected $description = 'Synchronize live Google Sheet/Meta lead rows into Lead Control';

    public function handle(GoogleSheetLeadSyncService $sync): int
    {
        try {
            $result = $sync->sync($this->option('url'), $this->option('source'));
            $this->info("Fetched {$result['fetched']}; created {$result['created']}; updated {$result['updated']}; skipped {$result['skipped']}.");
            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }
}
