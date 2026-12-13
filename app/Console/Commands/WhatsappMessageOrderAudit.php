<?php

namespace App\Console\Commands;

use App\Models\WhatsappMessage;
use App\Services\WhatsappMessageOrdering;
use Illuminate\Console\Command;

class WhatsappMessageOrderAudit extends Command
{
    protected $signature = 'whatsapp:message-order-audit {--conversation-id= : WhatsApp conversation ID to inspect}';

    protected $description = 'Audit WhatsApp message canonical ordering for a conversation';

    public function handle(): int
    {
        $conversationId = (int) $this->option('conversation-id');
        if ($conversationId <= 0) {
            $this->error('Please pass --conversation-id=');

            return self::FAILURE;
        }

        $messages = WhatsappMessage::query()
            ->where('conversation_id', $conversationId)
            ->select('whatsapp_messages.*')
            ->selectRaw(WhatsappMessageOrdering::canonicalExpression('whatsapp_messages').' as canonical_order_at')
            ->tap(fn ($query) => WhatsappMessageOrdering::applyAscending($query, 'whatsapp_messages'))
            ->get();

        $legacyIds = WhatsappMessage::query()
            ->where('conversation_id', $conversationId)
            ->orderByRaw('COALESCE(whatsapp_timestamp, sent_at, created_at) ASC')
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $canonicalIds = $messages->pluck('id')->all();

        $this->line('conversation_id: '.$conversationId);
        $this->line('messages_scanned: '.$messages->count());
        $this->line('legacy_order_differs_from_canonical: '.($legacyIds !== $canonicalIds ? 'yes' : 'no'));

        $this->table(
            ['id', 'direction', 'whatsapp_timestamp', 'created_at', 'canonical_order_at', 'body preview'],
            $messages->map(fn (WhatsappMessage $message): array => [
                $message->id,
                $message->direction,
                optional($message->whatsapp_timestamp)->toDateTimeString(),
                optional($message->created_at)->toDateTimeString(),
                (string) ($message->canonical_order_at ?? WhatsappMessageOrdering::at($message)?->toDateTimeString()),
                mb_substr(trim((string) $message->body), 0, 80),
            ])->all(),
        );

        if ($legacyIds !== $canonicalIds) {
            $this->warn('Legacy/API order would differ if plain whatsapp_timestamp ordering is used.');
        }

        return self::SUCCESS;
    }
}
