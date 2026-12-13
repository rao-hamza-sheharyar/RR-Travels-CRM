<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelnyxCallControlClient
{
    public function dial(array $payload): array
    {
        $payload['connection_id'] = $payload['connection_id'] ?? (string) config('telnyx.voice_connection_id');
        $payload['webhook_url'] = $payload['webhook_url'] ?? $this->voiceWebhookUrl();
        $payload['webhook_url_method'] = $payload['webhook_url_method'] ?? 'POST';

        $failover = trim((string) config('telnyx.voice_failover_webhook_url'));
        if ($failover !== '' && blank($payload['webhook_failover_url'] ?? null)) {
            $payload['webhook_failover_url'] = $failover;
        }

        return $this->data($this->request()->post('https://api.telnyx.com/v2/calls', $payload), 'Telnyx call could not be initiated.');
    }

    public function answer(string $callControlId, array $payload = []): array
    {
        return $this->command($callControlId, 'answer', $payload, 'Telnyx incoming call could not be answered.');
    }

    public function bridge(string $callControlId, string $otherCallControlId, array $payload = []): array
    {
        $payload['call_control_id'] = $otherCallControlId;

        return $this->command($callControlId, 'bridge', $payload, 'Telnyx call legs could not be bridged.');
    }

    public function speak(string $callControlId, string $text, array $payload = []): array
    {
        $payload['payload'] = $text;
        $payload['voice'] = $payload['voice'] ?? (string) config('telnyx.contact_center.voice', 'female');
        $payload['language'] = $payload['language'] ?? (string) config('telnyx.contact_center.language', 'en-GB');

        return $this->command($callControlId, 'speak', $payload, 'Telnyx announcement could not be played.');
    }

    public function hangup(string $callControlId, array $payload = []): array
    {
        return $this->command($callControlId, 'hangup', $payload, 'Telnyx call could not be ended.');
    }

    public function createTelephonyCredential(int|string $connectionId, array $payload = []): array
    {
        $payload['connection_id'] = (string) $connectionId;

        return $this->data(
            $this->request()->post('https://api.telnyx.com/v2/telephony_credentials', $payload),
            'Telnyx WebRTC credential could not be created.',
        );
    }

    public function createTelephonyToken(string $credentialId): string
    {
        $response = $this->request()->post(
            'https://api.telnyx.com/v2/telephony_credentials/'.rawurlencode($credentialId).'/token'
        );

        if (! $response->successful()) {
            throw new RuntimeException($this->error($response, 'Telnyx WebRTC token could not be generated.'));
        }

        $rawBody = trim($response->body());
        $decoded = json_decode($rawBody, true);
        $candidates = [
            is_string($decoded) ? $decoded : null,
            is_array($decoded) ? data_get($decoded, 'data.token') : null,
            is_array($decoded) ? data_get($decoded, 'data.access_token') : null,
            is_array($decoded) ? data_get($decoded, 'token') : null,
            is_array($decoded) ? data_get($decoded, 'access_token') : null,
            is_array($decoded) && is_string($decoded['data'] ?? null) ? $decoded['data'] : null,
            $rawBody,
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $token = trim($candidate, "\" \t\n\r\0\x0B");
            if ($token !== '' && preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token) === 1) {
                return $token;
            }
        }

        $contentType = (string) $response->header('Content-Type');
        throw new RuntimeException(
            'Telnyx WebRTC token response was invalid. HTTP '.$response->status().
            ', content type '.($contentType !== '' ? $contentType : 'unknown').
            ', body length '.strlen($rawBody).'.'
        );
    }

    public function deleteTelephonyCredential(string $credentialId): void
    {
        $response = $this->request()->delete(
            'https://api.telnyx.com/v2/telephony_credentials/'.rawurlencode($credentialId)
        );

        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException($this->error($response, 'Telnyx WebRTC credential could not be revoked.'));
        }
    }

    private function command(string $callControlId, string $action, array $payload, string $fallback): array
    {
        if (trim($callControlId) === '') {
            throw new RuntimeException('Telnyx call control ID is required.');
        }

        return $this->data(
            $this->request()->post(
                'https://api.telnyx.com/v2/calls/'.rawurlencode($callControlId).'/actions/'.$action,
                $payload,
            ),
            $fallback,
        );
    }

    private function request()
    {
        $apiKey = trim((string) config('telnyx.api_key'));
        if ($apiKey === '') {
            throw new RuntimeException('Telnyx API key is not configured.');
        }

        return Http::acceptJson()
            ->asJson()
            ->withToken($apiKey)
            ->timeout(max(1, (int) config('telnyx.request_timeout', 10)));
    }

    private function data(Response $response, string $fallback): array
    {
        if (! $response->successful()) {
            throw new RuntimeException($this->error($response, $fallback));
        }

        $data = $response->json('data');

        return is_array($data) ? $data : [];
    }

    private function error(Response $response, string $fallback): string
    {
        return (string) (
            data_get($response->json(), 'errors.0.detail')
            ?: data_get($response->json(), 'errors.0.title')
            ?: data_get($response->json(), 'message')
            ?: $fallback
        );
    }

    private function voiceWebhookUrl(): string
    {
        return trim((string) config('telnyx.voice_webhook_url'))
            ?: url('/webhooks/telnyx/voice');
    }
}
