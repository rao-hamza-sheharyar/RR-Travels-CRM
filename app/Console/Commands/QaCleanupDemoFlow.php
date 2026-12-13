<?php

namespace App\Console\Commands;

use App\Services\QaDemoFlowService;
use Illuminate\Console\Command;

class QaCleanupDemoFlow extends Command
{
    protected $signature = 'qa:cleanup-demo-flow {--force : Skip confirmation}';

    protected $description = 'Remove only QA-DEMO-prefixed CRM demo records.';

    public function handle(QaDemoFlowService $qa): int
    {
        $this->warn('This command deletes only records identified by the QA-DEMO prefix and linked QA-DEMO children.');

        if (! $this->option('force') && ! $this->confirm('Remove QA-DEMO records now?', true)) {
            $this->warn('Cancelled. No data was changed.');

            return self::FAILURE;
        }

        $deleted = $qa->cleanup();

        $this->components->info('QA cleanup complete.');
        foreach ($deleted as $table => $count) {
            $this->line(sprintf('%s: %d', $table, $count));
        }

        return self::SUCCESS;
    }
}
