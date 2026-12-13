<?php

namespace App\Console\Commands;

use App\Services\LeadInquiryService;
use Illuminate\Console\Command;

class CheckInquiryFollowUps extends Command
{
    protected $signature = 'inquiries:check-followups';
    protected $description = 'Mark due active inquiry follow-ups as overdue';

    public function handle(LeadInquiryService $inquiries): int
    {
        $updated = $inquiries->refreshFollowUps();

        $this->info("Refreshed {$updated} inquiry follow-up record(s).");

        return self::SUCCESS;
    }
}
