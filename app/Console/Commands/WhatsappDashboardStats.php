<?php

namespace App\Console\Commands;

use App\Services\WhatsappReadStateService;
use Illuminate\Console\Command;

class WhatsappDashboardStats extends Command
{
    protected $signature = 'whatsapp:dashboard-stats';

    protected $description = 'Show WhatsApp dashboard live/open/pending read-state metrics';

    public function handle(WhatsappReadStateService $readStates): int
    {
        $stats = $readStates->dashboardStats();

        foreach ($stats as $key => $value) {
            if (is_array($value)) {
                $this->line($key.': '.json_encode($value));
                continue;
            }

            $this->line($key.': '.$value);
        }

        return self::SUCCESS;
    }
}
