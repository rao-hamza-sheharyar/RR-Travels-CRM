<?php

namespace App\Console\Commands;

use App\Services\WhatsappInquiryLeadSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class SyncWhatsappInquiryLeads extends Command
{
    protected $signature = 'whatsapp:sync-inquiry-leads
        {--dry-run : Inspect missing WhatsApp inquiry leads without writing}
        {--apply : Create/link/update missing WhatsApp inquiry leads}
        {--from-date= : Only scan inbound messages on or after this date}
        {--conversation-id= : Only sync one WhatsApp conversation}';

    protected $description = 'Create, link, and assignment-sync CRM inquiry leads for WhatsApp inbound conversations';

    public function handle(WhatsappInquiryLeadSyncService $sync): int
    {
        $dryRun = ! (bool) $this->option('apply') || (bool) $this->option('dry-run');
        $fromDate = filled($this->option('from-date')) ? Carbon::parse((string) $this->option('from-date')) : null;
        $conversationId = filled($this->option('conversation-id')) ? (int) $this->option('conversation-id') : null;
        $conversationIds = $sync->inboundConversationIds($fromDate, $conversationId);

        $stats = [
            'total_inbound_conversations' => $conversationIds->count(),
            'existing_linked_leads' => 0,
            'missing_leads_created' => 0,
            'assignment_synced' => 0,
            'left_unassigned' => 0,
            'errors' => 0,
        ];

        foreach ($conversationIds as $id) {
            try {
                $result = $sync->syncConversation((int) $id, $dryRun);

                if (! empty($result['error'])) {
                    $stats['errors']++;
                    $this->warn("Conversation {$id}: {$result['error']}");
                    continue;
                }

                if (! empty($result['lead_id']) && empty($result['created']) && empty($result['would_create'])) {
                    $stats['existing_linked_leads']++;
                }

                if (! empty($result['created']) || ! empty($result['would_create'])) {
                    $stats['missing_leads_created']++;
                }

                if (! empty($result['assignment_synced']) || ! empty($result['would_sync_assignment'])) {
                    $stats['assignment_synced']++;
                }

                if (! empty($result['left_unassigned'])) {
                    $stats['left_unassigned']++;
                }
            } catch (Throwable $exception) {
                $stats['errors']++;
                $this->warn("Conversation {$id}: {$exception->getMessage()}");
            }
        }

        $this->line($dryRun ? 'Mode: dry-run' : 'Mode: apply');
        $this->line('total inbound conversations: '.$stats['total_inbound_conversations']);
        $this->line('existing linked leads: '.$stats['existing_linked_leads']);
        $this->line(($dryRun ? 'missing leads would create: ' : 'missing leads created: ').$stats['missing_leads_created']);
        $this->line('assignment synced: '.$stats['assignment_synced']);
        $this->line('left unassigned: '.$stats['left_unassigned']);
        $this->line('errors: '.$stats['errors']);

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
