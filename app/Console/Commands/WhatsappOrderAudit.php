<?php

namespace App\Console\Commands;

use App\Models\WhatsappMessage;
use App\Services\WhatsappMessageOrdering;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class WhatsappOrderAudit extends Command
{
    protected $signature = 'whatsapp:order-audit {--conversation-id= : Conversation ID to inspect} {--search= : Search message body and inspect matching conversations}';

    protected $description = 'Audit canonical WhatsApp message ordering by conversation or message search.';

    public function handle(): int
    {
        $conversationId = (int) $this->option('conversation-id');
        $search = trim((string) $this->option('search'));

        if ($conversationId <= 0 && $search === '') {
            $this->error('Provide --conversation-id=ID or --search="text"');
            return self::FAILURE;
        }

        $conversationIds = collect();
        if ($conversationId > 0) {
            $conversationIds->push($conversationId);
        }
        if ($search !== '') {
            $conversationIds = $conversationIds->merge(
                DB::table('whatsapp_messages')
                    ->where('body', 'like', '%'.$search.'%')
                    ->whereNotNull('conversation_id')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->pluck('conversation_id')
            );
        }

        $conversationIds = $conversationIds->filter()->unique()->values();
        if ($conversationIds->isEmpty()) {
            $this->warn('No matching conversations found.');
            return self::SUCCESS;
        }

        foreach ($conversationIds as $id) {
            $this->auditConversation((int) $id);
        }

        return self::SUCCESS;
    }

    private function auditConversation(int $conversationId): void
    {
        $messages = WhatsappMessage::query()
            ->where('conversation_id', $conversationId)
            ->select('whatsapp_messages.*')
            ->selectRaw(WhatsappMessageOrdering::canonicalExpression('whatsapp_messages').' as api_canonical_order_at')
            ->tap(fn ($query) => WhatsappMessageOrdering::applyAscending($query, 'whatsapp_messages'))
            ->get();

        $createdOrder = WhatsappMessage::query()
            ->where('conversation_id', $conversationId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $canonicalOrder = $messages->pluck('id')->all();

        $this->newLine();
        $this->line('conversation_id: '.$conversationId);
        $this->line('messages_scanned: '.$messages->count());
        $this->line('created_at_order_differs_from_canonical: '.($createdOrder !== $canonicalOrder ? 'yes' : 'no'));

        $this->table(
            ['id', 'direction', 'type', 'body preview', 'created_at', 'sent_at', 'whatsapp_timestamp', 'payload timestamp', 'canonical_order_at', 'expected_utc_order_at', 'sequence', 'basis', 'timezone basis', 'warning'],
            $messages->map(function (WhatsappMessage $message): array {
                $payload = is_array($message->payload) ? $message->payload : [];
                $payloadTimestamp = data_get($payload, 'timestamp')
                    ?? data_get($payload, 'message.timestamp')
                    ?? data_get($payload, 'messages.0.timestamp')
                    ?? '-';

                $expectedUtc = WhatsappMessageOrdering::expectedUtcAt($message)?->toDateTimeString();
                $apiCanonical = (string) ($message->api_canonical_order_at ?: WhatsappMessageOrdering::at($message)?->toDateTimeString());
                $warning = $message->direction === 'outbound_admin' && $expectedUtc && $apiCanonical !== $expectedUtc
                    ? 'stored canonical differs from expected UTC'
                    : '';

                return [
                    $message->id,
                    $message->direction,
                    $message->message_type,
                    mb_substr(trim((string) $message->body), 0, 70),
                    optional($message->created_at)->toDateTimeString(),
                    optional($message->sent_at)->toDateTimeString() ?: '-',
                    optional($message->whatsapp_timestamp)->toDateTimeString() ?: '-',
                    $payloadTimestamp,
                    $apiCanonical,
                    $expectedUtc ?: '-',
                    $message->canonical_order_sequence ?: $message->id,
                    WhatsappMessageOrdering::basis($message),
                    WhatsappMessageOrdering::timezoneBasis($message),
                    $warning,
                ];
            })->all()
        );

        $mismatchCount = $messages->filter(fn (WhatsappMessage $message): bool => $message->direction === 'outbound_admin'
            && WhatsappMessageOrdering::expectedUtcAt($message)?->toDateTimeString() !== (string) ($message->api_canonical_order_at ?: WhatsappMessageOrdering::at($message)?->toDateTimeString()))->count();

        if ($createdOrder !== $canonicalOrder) {
            $this->warn('Warning: created_at order differs from canonical WhatsApp order. Inbox/API should use canonical order.');
        }
        if ($mismatchCount > 0) {
            $this->warn("Warning: {$mismatchCount} outbound_admin message(s) have stored canonical time different from expected UTC. Run whatsapp:repair-message-order --apply.");
        }
    }
}