<?php

namespace App\Console\Commands;

use App\Models\WhatsappMessage;
use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsappReferralPreviewResolver;
use Illuminate\Console\Command;

class BackfillWhatsappReferralPreviews extends Command
{
    protected $signature = 'whatsapp:backfill-referral-previews
        {--dry-run : Report messages that can be backfilled without writing}
        {--apply : Store normalized referral preview data in message payloads}';

    protected $description = 'Extract WhatsApp click-to-ad referral previews from stored payloads without duplicating messages.';

    public function handle(WhatsappReferralPreviewResolver $resolver): int
    {
        $apply = (bool) $this->option('apply');
        $stats = [
            'scanned' => 0,
            'with_referral' => 0,
            'from_webhook_event' => 0,
            'already_backfilled' => 0,
            'would_update' => 0,
            'updated' => 0,
        ];

        WhatsappMessage::query()
            ->whereNotNull('payload')
            ->orderBy('id')
            ->chunkById(250, function ($messages) use ($resolver, $apply, &$stats): void {
                foreach ($messages as $message) {
                    $stats['scanned']++;
                    $payload = is_array($message->payload) ? $message->payload : [];
                    $preview = $resolver->forPayload($payload);
                    $eventPayload = null;

                    if (! $preview && filled($message->whatsapp_message_id)) {
                        $eventPayload = WhatsappWebhookEvent::query()
                            ->where('whatsapp_message_id', $message->whatsapp_message_id)
                            ->whereNotNull('payload')
                            ->latest('id')
                            ->value('payload');
                        $preview = $resolver->forPayload($eventPayload);
                        if ($preview) {
                            $stats['from_webhook_event']++;
                        }
                    }

                    if (! $preview) {
                        continue;
                    }

                    $stats['with_referral']++;

                    if (is_array(data_get($payload, 'referral_preview'))) {
                        $stats['already_backfilled']++;
                        continue;
                    }

                    if (! $apply) {
                        $stats['would_update']++;
                        continue;
                    }

                    $payload['referral_preview'] = $preview;
                    $payload['original_body'] = $resolver->originalBody($payload, $message->body)
                        ?: $resolver->originalBody($eventPayload, $message->body);
                    $message->forceFill(['payload' => $payload])->save();
                    $stats['updated']++;
                }
            });

        $this->line($apply ? 'Mode: apply' : 'Mode: dry-run');
        foreach ($stats as $key => $value) {
            $this->line(str_replace('_', ' ', $key).': '.$value);
        }

        return self::SUCCESS;
    }
}
