<?php

namespace App\Console\Commands;

use App\Services\LeadInquiryService;
use Illuminate\Console\Command;

class RefreshInquiryFollowUps extends Command
{
    protected $signature = 'inquiries:refresh-followups {--lead_id= : Refresh one lead only}';
    protected $description = 'Safely recalculate inquiry follow-up status, overdue state, and WhatsApp activity';

    public function handle(LeadInquiryService $inquiries): int
    {
        $leadId = $this->option('lead_id') ? (int) $this->option('lead_id') : null;
        $updated = $inquiries->refreshFollowUps($leadId);

        $this->info("Refreshed {$updated} inquiry follow-up record(s).");

        return self::SUCCESS;
    }
}
