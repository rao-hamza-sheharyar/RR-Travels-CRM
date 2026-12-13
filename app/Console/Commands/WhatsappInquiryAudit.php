<?php

namespace App\Console\Commands;

use App\Services\WhatsappInquiryLeadSyncService;
use Illuminate\Console\Command;

class WhatsappInquiryAudit extends Command
{
    protected $signature = 'whatsapp:inquiry-audit';

    protected $description = 'Audit WhatsApp conversations against CRM inquiry leads';

    public function handle(WhatsappInquiryLeadSyncService $sync): int
    {
        $stats = $sync->audit();

        $this->line('inbound WhatsApp conversations count: '.$stats['inbound_whatsapp_conversations']);
        $this->line('WhatsApp leads count: '.$stats['whatsapp_leads']);
        $this->line('inbound conversations without lead: '.$stats['inbound_conversations_without_lead']);
        $this->line('leads without conversation link: '.$stats['leads_without_conversation_link']);
        $this->line('assigned conversations where linked lead assignment differs: '.$stats['assignment_mismatches']);
        $this->line('unassigned fresh WhatsApp leads count: '.$stats['unassigned_fresh_whatsapp_leads']);

        if (($stats['sample_missing'] ?? []) !== []) {
            $this->table(['conversation_id', 'phone'], array_map(
                fn (array $row): array => [$row['id'], $row['phone']],
                $stats['sample_missing'],
            ));
        }

        return self::SUCCESS;
    }
}
