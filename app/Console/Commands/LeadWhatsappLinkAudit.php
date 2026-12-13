<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeadWhatsappLinkAudit extends Command
{
    protected $signature = 'leads:whatsapp-link-audit {--phone= : Phone number to audit, e.g. +447355070576}';

    protected $description = 'Audit whether CRM leads are linked to real WhatsApp conversations by normalized phone';

    public function handle(): int
    {
        $phone = (string) $this->option('phone');
        $normalized = $this->normalizePhone($phone);

        if ($normalized === '') {
            $this->error('Provide --phone= with a usable phone number.');

            return self::FAILURE;
        }

        $leads = DB::table('crm_leads')
            ->where(function ($query) use ($normalized): void {
                $query->where('normalized_phone', $normalized)
                    ->orWhereRaw($this->normalizedPhoneSql('phone').' = ?', [$normalized]);
            })
            ->orderByDesc('id')
            ->get(['id', 'source', 'name', 'phone', 'normalized_phone', 'whatsapp_conversation_id']);

        if ($leads->isEmpty()) {
            $this->warn('No CRM lead found for normalized phone +'.$normalized.'.');
        }

        $phoneConversation = Schema::hasTable('whatsapp_conversations')
            ? DB::table('whatsapp_conversations')
                ->whereRaw($this->normalizedPhoneSql('phone').' = ?', [$normalized])
                ->orderByDesc(DB::raw('COALESCE(last_message_at, updated_at, created_at)'))
                ->first(['id', 'phone', 'lead_id'])
            : null;

        $rows = $leads->map(function ($lead) use ($normalized, $phoneConversation): array {
            $linkedConversation = $lead->whatsapp_conversation_id && Schema::hasTable('whatsapp_conversations')
                ? DB::table('whatsapp_conversations')->where('id', $lead->whatsapp_conversation_id)->first(['id'])
                : null;
            $conversationExists = (bool) ($linkedConversation ?: $phoneConversation);
            $suggestedAction = $linkedConversation
                ? 'Open linked WhatsApp conversation'
                : ($phoneConversation ? 'Link existing WhatsApp conversation #'.$phoneConversation->id : 'Start WhatsApp chat');

            return [
                'lead_id' => $lead->id,
                'source' => $lead->source ?: '-',
                'normalized_phone' => '+'.$normalized,
                'whatsapp_conversation_id' => $lead->whatsapp_conversation_id ?: '-',
                'conversation_exists' => $conversationExists ? 'yes' : 'no',
                'suggested_action' => $suggestedAction,
            ];
        });

        $this->info('Lead WhatsApp link audit for +'.$normalized);
        if ($phoneConversation) {
            $this->line('Phone-matched conversation: #'.$phoneConversation->id.' / '.$phoneConversation->phone);
        } else {
            $this->line('Phone-matched conversation: none');
        }
        if ($rows->isNotEmpty()) {
            $this->table(['lead id', 'source', 'normalized phone', 'whatsapp_conversation_id', 'conversation exists', 'suggested action'], $rows->all());
        }

        return self::SUCCESS;
    }

    private function normalizePhone(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?: '';
    }

    private function normalizedPhoneSql(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, 'p:', ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '')";
    }
}