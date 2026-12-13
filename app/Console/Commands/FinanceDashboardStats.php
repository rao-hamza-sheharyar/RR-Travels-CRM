<?php

namespace App\Console\Commands;

use App\Services\FinanceDashboardService;
use Illuminate\Console\Command;

class FinanceDashboardStats extends Command
{
    protected $signature = 'finance:dashboard-stats';

    protected $description = 'Show Finance Team dashboard counters';

    public function handle(FinanceDashboardService $dashboard): int
    {
        foreach ($dashboard->stats() as $key => $value) {
            $this->line($key.': '.$value);
        }

        return self::SUCCESS;
    }
}
