<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class SocketIoBroadcaster
{
    public function broadcast(string $event, array $payload, ?string $room = null): void
    {
        $url = rtrim((string) config('services.socket_io.internal_url'), '/').'/broadcast';
        $secret = (string) config('services.socket_io.internal_secret');

        try {
            $request = Http::timeout(2);

            if ($secret !== '') {
                $request = $request->withHeaders(['X-Socket-Secret' => $secret]);
            }

            $request->post($url, [
                'event' => $event,
                'payload' => $payload,
                'room' => $room,
            ]);
        } catch (Throwable) {
            // Realtime delivery must never break the CRM request lifecycle.
        }
    }
}
