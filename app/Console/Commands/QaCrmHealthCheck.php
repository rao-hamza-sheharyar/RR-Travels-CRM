<?php

namespace App\Console\Commands;

use App\Services\QaDemoFlowService;
use Illuminate\Console\Command;

class QaCrmHealthCheck extends Command
{
    protected $signature = 'qa:crm-health-check';

    protected $description = 'Print CRM QA health diagnostics without modifying data.';

    public function handle(QaDemoFlowService $qa): int
    {
        $health = $qa->healthCheck();
        $this->components->info('CRM QA health check');

        foreach ($health as $label => $value) {
            $this->line($label.': '.$this->formatValue($value));
        }

        return self::SUCCESS;
    }

    private function formatValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'OK' : 'CHECK';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]';
        }

        return (string) $value;
    }
}
