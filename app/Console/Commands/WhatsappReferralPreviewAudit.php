<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\WhatsappMessageOrdering;
use App\Services\WhatsappMessageTextResolver;
use App\Services\WhatsappReferralPreviewResolver;
use Illuminate\Console\Command;

class WhatsappReferralPreviewAudit extends Command
{
    protected $signature = 'whatsapp:referral-preview-audit {--conversation-id=}';

    protected $description = 'Audit WhatsApp messages for Meta ad/click-to-WhatsApp referral preview metadata.';

    public function handle(WhatsappReferralPreviewResolver $referrals, WhatsappMessageTextResolver $textResolver): int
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

        $messages = WhatsappMessage::query()
            ->where('conversation_id', $conversationId)
            ->select('whatsapp_messages.*')
            ->selectRaw(WhatsappMessageOrdering::canonicalExpression('whatsapp_messages').' as canonical_order_at')
            ->tap(fn ($query) => WhatsappMessageOrdering::applyAscending($query, 'whatsapp_messages'))
            ->get();

        $rows = $messages->map(function (WhatsappMessage $message) use ($referrals, $textResolver): array {
            $preview = $referrals->forPayload($message->payload ?? []);

            return [
                'message_id' => $message->id,
                'direction' => $message->direction,
                'type' => $message->message_type,
                'has_referral' => $preview ? 'yes' : 'no',
                'source_url' => $this->preview((string) ($preview['source_url'] ?? ''), 36),
                'title' => $this->preview((string) (($preview['title'] ?? null) ?: ($preview['headline'] ?? '')), 36),
                'media_found' => filled($preview['media_url'] ?? null) || filled($preview['thumbnail_url'] ?? null) ? 'yes' : 'no',
                'original_body' => $this->preview((string) ($referrals->originalBody($message->payload ?? [], $message->body) ?? ''), 48),
                'display_body' => $this->preview($textResolver->forModel($message), 48),
            ];
        });

        $this->line('Conversation ID: '.$conversation->id);
        $this->line('Phone: '.$conversation->phone);
        $this->line('Messages scanned: '.$messages->count());
        $this->line('Messages with referral: '.$rows->where('has_referral', 'yes')->count());
        $this->table(['message id', 'direction', 'type', 'has referral', 'source url', 'title', 'media found', 'original body', 'display body'], $rows->toArray());

        return self::SUCCESS;
    }

    private function preview(string $value, int $limit): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 3).'...' : $value;
    }
}
