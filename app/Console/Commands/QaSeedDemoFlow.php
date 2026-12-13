<?php

namespace App\Console\Commands;

use App\Services\QaDemoFlowService;
use Illuminate\Console\Command;

class QaSeedDemoFlow extends Command
{
    protected $signature = 'qa:seed-demo-flow {--force : Skip production safety confirmation}';

    protected $description = 'Create a production-safe QA-DEMO CRM journey for automated QA.';

    public function handle(QaDemoFlowService $qa): int
    {
        $this->warn('This command creates only QA-DEMO-prefixed demo records.');
        $this->line('Recommended target: staging/test database. Production is allowed only for QA-DEMO records.');

        if (! $this->option('force') && ! $this->confirm('Continue creating/updating QA-DEMO records?', true)) {
            $this->warn('Cancelled. No data was changed.');

            return self::FAILURE;
        }

        $ids = $qa->seed();

        $this->components->info('QA demo flow seeded.');
        foreach ($ids as $name => $id) {
            $this->line(sprintf('%s: %s', $name, $id ?? 'skipped'));
        }

        return self::SUCCESS;
    }
}
