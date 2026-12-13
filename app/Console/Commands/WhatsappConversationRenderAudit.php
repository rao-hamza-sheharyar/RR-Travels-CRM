<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\WhatsappMessageOrdering;
use App\Services\WhatsappMessageTextResolver;
use Illuminate\Console\Command;

class WhatsappConversationRenderAudit extends Command
{
    protected $signature = 'whatsapp:conversation-render-audit {--conversation-id=}';

    protected $description = 'Audit whether a WhatsApp conversation has API/renderable messages for the inbox panel.';

    public function handle(WhatsappMessageTextResolver $textResolver): int
    {
        $conversationId = (int) $this->option('conversation-id');
        if ($conversationId <= 0) {
            $this->error('Provide --conversation-id=ID');

            return self::FAILURE;
        }

        $conversation = WhatsappConversation::query()->find($conversationId);
        if (! $conversation) {
            $this->error("Conversation {$conversationId} not found.");

            return self::FAILURE;
        }

        $dbMessages = WhatsappMessage::query()
            ->where('conversation_id', $conversationId)
            ->orderBy('id')
            ->get();

        $apiMessages = WhatsappMessage::query()
            ->with('reactions')
            ->where('conversation_id', $conversationId)
            ->select('whatsapp_messages.*')
            ->selectRaw(WhatsappMessageOrdering::canonicalExpression('whatsapp_messages').' as canonical_order_at')
            ->tap(fn ($query) => WhatsappMessageOrdering::applyAscending($query, 'whatsapp_messages'))
            ->get();

        $renderable = 0;
        $skipped = [];
        $rows = $apiMessages->map(function (WhatsappMessage $message) use ($textResolver, &$renderable, &$skipped): array {
            $display = trim((string) $textResolver->forModel($message));
            $supportedDirection = in_array($message->direction, ['inbound', 'outbound_admin', 'outbound_app', 'system'], true);
            $supportedType = filled($message->message_type);

            if ($display !== '' && $supportedDirection && $supportedType) {
                $renderable++;
            } else {
                $skipped[] = [
                    'id' => $message->id,
                    'reason' => trim(implode(', ', array_filter([
                        $display === '' ? 'empty display text' : null,
                        ! $supportedDirection ? 'unsupported direction '.$message->direction : null,
                        ! $supportedType ? 'missing message_type' : null,
                    ]))),
                ];
            }

            return [
                'id' => $message->id,
                'direction' => $message->direction,
                'type' => $message->message_type,
                'status' => $message->status,
                'source' => data_get($message->payload, 'source') ?: '-',
                'history' => WhatsappMessageOrdering::isHistory($message) ? 'yes' : 'no',
                'live' => WhatsappMessageOrdering::isHistory($message) ? 'no' : 'yes',
                'basis' => WhatsappMessageOrdering::basis($message),
                'whatsapp_timestamp' => optional($message->whatsapp_timestamp)->toDateTimeString(),
                'created_at' => optional($message->created_at)->toDateTimeString(),
                'canonical_order_at' => $message->canonical_order_at ?: WhatsappMessageOrdering::at($message)?->toDateTimeString(),
                'display' => mb_substr($display, 0, 90),
            ];
        });

        $this->line('Conversation ID: '.$conversation->id);
        $this->line('Phone: '.$conversation->phone);
        $this->line('Lead ID: '.($conversation->lead_id ?: '-'));
        $this->line('DB message count: '.$dbMessages->count());
        $this->line('API message count: '.$apiMessages->count());
        $this->line('Rendered/supported message count: '.$renderable);
        $this->line('Skipped message count: '.count($skipped));

        if ($rows->isNotEmpty()) {
            $this->table(['id', 'direction', 'type', 'status', 'source', 'history', 'live', 'basis', 'whatsapp_timestamp', 'created_at', 'canonical_order_at', 'display'], $rows->toArray());
        }

        if ($skipped !== []) {
            $this->warn('Skipped messages:');
            $this->table(['id', 'reason'], $skipped);
        }

        return self::SUCCESS;
    }
}
