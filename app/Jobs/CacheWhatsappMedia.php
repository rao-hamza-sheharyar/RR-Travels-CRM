<?php

namespace App\Jobs;

use App\Http\Controllers\WhatsappController;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class CacheWhatsappMedia implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $messageId) {}

    public function handle(WhatsappController $controller): void
    {
        try {
            $controller->cacheMediaForMessage($this->messageId);
        } catch (Throwable) {
            // The attachment remains available through the on-demand media route.
        }
    }
}
