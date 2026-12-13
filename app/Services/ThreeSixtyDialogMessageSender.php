<?php

namespace App\Services;

class ThreeSixtyDialogMessageSender
{
    public function canSend(): bool
    {
        return config('services.whatsapp.provider') === '360dialog'
            && filled(config('services.360dialog.api_key'));
    }

    public function sendText(string $phone, string $body): array
    {
        return [
            'sent' => false,
            'prepared' => true,
            'provider' => '360dialog',
            'reason' => '360dialog outbound sending is intentionally disabled until final API credentials and docs are confirmed.',
        ];
    }
}
