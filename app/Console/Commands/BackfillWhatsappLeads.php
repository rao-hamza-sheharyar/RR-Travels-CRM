<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Services\WhatsappInquiryLeadSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillWhatsappLeads extends Command
{
    protected $signature = 'leads:backfill-whatsapp {--dry-run : Inspect missing links without changing data}';
    protected $description = 'Create or link missing CRM leads from existing inbound Meta/Dualhook WhatsApp messages';

    public function handle(WhatsappInquiryLeadSyncService $sync): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $conversationIds = DB::table('whatsapp_messages')
            ->where('direction', 'inbound')
            ->distinct()
            ->orderBy('conversation_id')
            ->pluck('conversation_id');

        $inboundMessages = DB::table('whatsapp_messages')
            ->where('direction', 'inbound')
            ->count();
        $missingBefore = WhatsappConversation::query()
            ->whereIn('id', $conversationIds)
            ->whereNull('lead_id')
            ->count();
        $created = 0;
        $linked = 0;
        $processed = 0;

        $this->line('Inbound WhatsApp messages: '.$inboundMessages);
        $this->line('Conversations with inbound messages: '.$conversationIds->count());
        $this->line('Inbound conversations without linked lead: '.$missingBefore);

        if ($dryRun) {
            $this->warn('Dry run only: no leads or conversation links were changed.');
            return self::SUCCESS;
        }

        foreach ($conversationIds as $conversationId) {
            $conversation = WhatsappConversation::query()->find($conversationId);
            if (! $conversation) continue;

            $leadCountBefore = DB::table('crm_leads')->count();
            $previousLeadId = $conversation->lead_id;
            $result = $sync->syncConversation($conversation->fresh());
            if (empty($result['skipped'])) {
                $processed++;
            }

            $freshConversation = $conversation->fresh();
            if (DB::table('crm_leads')->count() > $leadCountBefore) $created++;
            if (! $previousLeadId && $freshConversation?->lead_id) $linked++;
        }

        $missingAfter = WhatsappConversation::query()
            ->whereIn('id', $conversationIds)
            ->whereNull('lead_id')
            ->count();

        $this->info("Processed {$processed} inbound conversation(s); created {$created} lead(s); linked {$linked} conversation(s).");
        $this->line('Remaining inbound conversations without linked lead: '.$missingAfter);

        return $missingAfter > 0 ? self::FAILURE : self::SUCCESS;
    }
}
