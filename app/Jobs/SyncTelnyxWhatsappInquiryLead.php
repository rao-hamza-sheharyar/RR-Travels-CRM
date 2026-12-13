<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SyncTelnyxWhatsappInquiryLead implements
    ShouldQueue,
    ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $timeout = 120;

    public int $uniqueFor = 120;

    public function __construct(
        public string $providerMessageId
    ) {
    }

    public function uniqueId(): string
    {
        return 'telnyx-whatsapp-lead:'
            .$this->providerMessageId;
    }

    public function handle(): void
    {
        $message = DB::table('whatsapp_messages')
            ->where(
                'whatsapp_message_id',
                $this->providerMessageId
            )
            ->first([
                'id',
                'conversation_id',
                'direction',
                'payload',
            ]);

        if (! $message) {
            if ($this->attempts() < $this->tries) {
                $this->release(3);

                return;
            }

            throw new RuntimeException(
                'Telnyx WhatsApp message record was not found.'
            );
        }

        if (
            strtolower((string) $message->direction)
            !== 'inbound'
        ) {
            return;
        }

        $payload = json_decode(
            (string) $message->payload,
            true
        ) ?: [];

        $provider =
            data_get($payload, 'provider')
            ?? data_get($payload, 'event.provider')
            ?? data_get($payload, 'event.payload.provider');

        if (strtolower((string) $provider) !== 'telnyx') {
            return;
        }

        $conversationId = (int) $message->conversation_id;

        if ($conversationId < 1) {
            throw new RuntimeException(
                'Telnyx message has no valid conversation.'
            );
        }

        $exitCode = Artisan::call(
            'whatsapp:sync-inquiry-leads',
            [
                '--apply' => true,
                '--conversation-id' =>
                    (string) $conversationId,
            ]
        );

        $output = trim(Artisan::output());

        Log::info(
            'Automatic Telnyx WhatsApp lead sync completed.',
            [
                'provider_message_id' =>
                    $this->providerMessageId,

                'conversation_id' => $conversationId,
                'exit_code' => $exitCode,
                'command_output' => $output,
            ]
        );

        if ($exitCode !== 0) {
            throw new RuntimeException(
                'WhatsApp lead sync failed: '.$output
            );
        }
    }
}
