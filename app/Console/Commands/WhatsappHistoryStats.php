<?php

namespace App\Console\Commands;

use App\Models\WhatsappMessage;
use App\Models\WhatsappWebhookEvent;
use Illuminate\Console\Command;

class WhatsappHistoryStats extends Command
{
    protected $signature = 'whatsapp:history-stats';

    protected $description = 'Report WhatsApp official history import and visibility statistics';

    public function handle(): int
    {
        $historyWebhookRows = WhatsappWebhookEvent::query()
            ->where('event_type', 'webhook_post')
            ->where('payload', 'like', '%history%')
            ->count();

        $historyMessages = WhatsappMessage::query()
            ->where('payload->source', 'history');

        $historyMessagesTotal = (clone $historyMessages)->count();
        $historyConversations = (clone $historyMessages)->distinct('conversation_id')->count('conversation_id');
        $messagesByType = (clone $historyMessages)
            ->selectRaw('message_type, COUNT(*) as total')
            ->groupBy('message_type')
            ->pluck('total', 'message_type');

        $directionRows = (clone $historyMessages)
            ->selectRaw("conversation_id, SUM(CASE WHEN direction = 'inbound' THEN 1 ELSE 0 END) as inbound_total, SUM(CASE WHEN direction like 'outbound%' THEN 1 ELSE 0 END) as outbound_total")
            ->groupBy('conversation_id')
            ->get();

        $outboundOnly = $directionRows->filter(fn ($row) => (int) $row->outbound_total > 0 && (int) $row->inbound_total === 0)->count();
        $mixed = $directionRows->filter(fn ($row) => (int) $row->outbound_total > 0 && (int) $row->inbound_total > 0)->count();

        $discovered = 0;
        WhatsappWebhookEvent::query()
            ->where('event_type', 'webhook_post')
            ->where('payload', 'like', '%history%')
            ->select('id', 'payload')
            ->chunkById(100, function ($events) use (&$discovered): void {
                foreach ($events as $event) {
                    foreach (($event->payload['entry'] ?? []) as $entry) {
                        foreach (($entry['changes'] ?? []) as $change) {
                            foreach (($change['value']['history'] ?? []) as $history) {
                                foreach (($history['threads'] ?? []) as $thread) {
                                    $discovered += is_array($thread['messages'] ?? null) ? count($thread['messages']) : 0;
                                }
                                $discovered += is_array($history['messages'] ?? null) ? count($history['messages']) : 0;
                            }
                        }
                    }
                }
            });

        $this->line('total_history_webhook_rows: '.$historyWebhookRows);
        $this->line('total_history_messages_discovered: '.$discovered);
        $this->line('total_history_messages_in_whatsapp_messages: '.$historyMessagesTotal);
        $this->line('total_history_conversations: '.$historyConversations);
        foreach ($messagesByType as $type => $total) {
            $this->line('messages_by_type_'.$type.': '.$total);
        }
        $this->line('conversations_with_only_outbound_history: '.$outboundOnly);
        $this->line('conversations_with_inbound_and_outbound_history: '.$mixed);

        return self::SUCCESS;
    }
}
