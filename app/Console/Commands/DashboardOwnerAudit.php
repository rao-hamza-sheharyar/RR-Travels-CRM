<?php

namespace App\Console\Commands;

use App\Services\CrmOverviewService;
use Illuminate\Console\Command;

class DashboardOwnerAudit extends Command
{
    protected $signature = 'dashboard:owner-audit';

    protected $description = 'Print owner dashboard metrics and operational warnings from live CRM data';

    public function handle(CrmOverviewService $overview): int
    {
        $audit = $overview->audit();

        foreach ($audit as $key => $value) {
            if (is_array($value)) {
                $this->line($key.':');
                foreach ($value as $itemKey => $itemValue) {
                    if (is_array($itemValue)) {
                        $label = $itemValue['label'] ?? $itemValue['key'] ?? $itemKey;
                        $count = $itemValue['count'] ?? json_encode($itemValue);
                        $this->line('  - '.$label.': '.$count);
                    } else {
                        $this->line('  - '.$itemValue);
                    }
                }
            } else {
                $this->line($key.': '.($value ?? 'Not tracked yet'));
            }
        }

        return self::SUCCESS;
    }
}
