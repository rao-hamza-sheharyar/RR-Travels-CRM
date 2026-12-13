<?php

namespace App\Console\Commands;

use App\Services\QaDemoFlowService;
use Illuminate\Console\Command;

class QaRunDemoFlow extends Command
{
    protected $signature = 'qa:run-demo-flow {--seed : Seed/update QA-DEMO data before validating}';

    protected $description = 'Validate the full QA-DEMO CRM journey and print PASS/FAIL checks.';

    public function handle(QaDemoFlowService $qa): int
    {
        if ($this->option('seed')) {
            $qa->seed();
            $this->components->info('QA-DEMO records seeded before validation.');
        }

        $checks = $qa->validateDetailed();
        $failed = 0;

        foreach ($checks as $label => $check) {
            if ($check['passed'] === null) {
                $this->line("[SKIP] {$label} - optional table/column not supported");
                $this->line('       '.$this->details($check));
                continue;
            }

            if ($check['passed']) {
                $this->info("[PASS] {$label}");
            } else {
                $failed++;
                $this->error("[FAIL] {$label}");
            }

            $this->line('       '.$this->details($check));
        }

        $this->newLine();
        $failed === 0
            ? $this->components->info('QA demo flow validation passed.')
            : $this->components->error("QA demo flow validation failed: {$failed} check(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function details(array $check): string
    {
        return sprintf(
            'expected=%s | actual=%s | table=%s | ids=%s',
            $check['expected'] ?? '-',
            $check['actual'] ?? '-',
            $check['table'] ?? '-',
            json_encode($check['ids'] ?? [], JSON_UNESCAPED_SLASHES)
        );
    }
}
