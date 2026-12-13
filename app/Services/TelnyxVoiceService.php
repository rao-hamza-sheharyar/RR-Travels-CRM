<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class TelnyxVoiceService
{
    public function __construct(
        private OmnichannelActivityService $activities,
        private TelnyxCallRecordingService $recordings,
        private TelnyxContactCenterService $contactCenter,
    ) {}

    public function call(
        object $lead,
        object $agent,
        ?string $note = null,
        bool $recordingRequested = false,
        bool $staffNoticeAcknowledged = false,
    ): object {
        $this->ensureConfigured();

        if ($this->contactCenter->enabled()) {
            return $this->contactCenter->startOutboundCall(
                $lead,
                $agent,
                $note,
                $recordingRequested,
                $staffNoticeAcknowledged,
            );
        }

        if ($recordingRequested) {
            if (! $this->recordings->isReady()) {
                throw new RuntimeException('Secure Telnyx call recording is not fully configured.');
            }
            if (! $staffNoticeAcknowledged) {
                throw new RuntimeException('Staff must acknowledge the recording notice before starting a recorded call.');
            }
        }

        $to = $this->e164((string) ($lead->phone ?? ''), 'Recipient phone number');
        $from = $this->e164((string) config('telnyx.phone_number'), 'Telnyx caller number');
        $commandId = (string) Str::uuid();
        $clientState = base64_encode(json_encode([
            'lead_id' => (int) $lead->id,
            'agent_id' => (int) $agent->id,
            'command_id' => $commandId,
            'recording_requested' => $recordingRequested,
            'recording_notice_version' => $recordingRequested
                ? (string) config('telnyx.recording.notice_version')
                : null,
        ], JSON_UNESCAPED_SLASHES));

        $payload = [
            'connection_id' => (string) config('telnyx.voice_connection_id'),
            'to' => $to,
            'from' => $from,
            'command_id' => $commandId,
            'client_state' => $clientState,
            'webhook_url' => $this->voiceWebhookUrl(),
            'webhook_url_method' => 'POST',
        ];
        $failover = trim((string) config('telnyx.voice_failover_webhook_url'));
        if ($failover !== '') {
            $payload['webhook_failover_url'] = $failover;
        }

        $response = Http::acceptJson()
            ->asJson()
            ->withToken((string) config('telnyx.api_key'))
            ->timeout((int) config('telnyx.request_timeout', 10))
            ->post('https://api.telnyx.com/v2/calls', $payload);

        if (! $response->successful()) {
            $message = (string) data_get($response->json(), 'errors.0.detail', 'Telnyx call could not be initiated.');
            throw new RuntimeException($message);
        }

        $call = (array) data_get($response->json(), 'data', []);
        $callControlId = (string) ($call['call_control_id'] ?? '');
        if ($callControlId === '') {
            throw new RuntimeException('Telnyx call response did not include a call control ID.');
        }

        $activity = $this->activities->record([
            'lead_id' => $lead->id,
            'agent_id' => $agent->id,
            'customer_id' => $lead->customer_id ?? null,
            'booking_id' => $lead->booking_id ?? null,
            'channel' => 'call',
            'direction' => 'outbound',
            'provider' => 'telnyx',
            'provider_sid' => $callControlId,
            'external_event_id' => $callControlId.':queued',
            'status' => 'queued',
            'sender' => $from,
            'recipient' => $to,
            'body' => $note ?: ($recordingRequested ? 'Privacy-noticed Telnyx call initiated' : 'Telnyx call initiated'),
            'metadata' => [
                'command_id' => $commandId,
                'call_leg_id' => $call['call_leg_id'] ?? null,
                'call_session_id' => $call['call_session_id'] ?? null,
                'connection_id' => config('telnyx.voice_connection_id'),
                'recording_requested' => $recordingRequested,
                'recording_notice_version' => $recordingRequested
                    ? config('telnyx.recording.notice_version')
                    : null,
            ],
        ]);

        if ($recordingRequested) {
            $this->recordings->registerRequestedCall(
                $call,
                $lead,
                $agent,
                $activity,
                $staffNoticeAcknowledged,
            );
        }

        return $activity;
    }

    private function ensureConfigured(): void
    {
        if (! config('telnyx.enabled') || ! config('telnyx.voice_enabled', false)) {
            throw new RuntimeException('Telnyx Voice API is disabled.');
        }
        foreach (['api_key', 'phone_number', 'voice_connection_id'] as $key) {
            if (blank(config('telnyx.'.$key))) {
                throw new RuntimeException('Telnyx Voice API configuration is incomplete: '.$key.'.');
            }
        }
    }

    private function voiceWebhookUrl(): string
    {
        return trim((string) config('telnyx.voice_webhook_url'))
            ?: url('/webhooks/telnyx/voice');
    }

    private function e164(string $phone, string $label): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?: '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if ($digits === '' || str_starts_with($digits, '0')) {
            throw new RuntimeException($label.' must be in E.164 format.');
        }
        $normalized = '+'.$digits;
        if (! preg_match('/^\+[1-9]\d{7,14}$/', $normalized)) {
            throw new RuntimeException($label.' must be in E.164 format.');
        }

        return $normalized;
    }
}
