<?php

namespace App\Jobs;

use App\Models\WhatsappWebhookEvent;
use App\Services\ThreeSixtyDialogWebhookNormalizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class Process360DialogWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(public int $webhookEventId) {}

    public function handle(ThreeSixtyDialogWebhookNormalizer $normalizer): void
    {
        $event = WhatsappWebhookEvent::find($this->webhookEventId);

        if (! $event) {
            return;
        }

        try {
            $normalizer->process($event);
        } catch (Throwable $exception) {
            $event->update([
                'status' => 'failed',
                'processing_error' => $exception->getMessage(),
                'processed_at' => now(),
            ]);
        }
    }
}
