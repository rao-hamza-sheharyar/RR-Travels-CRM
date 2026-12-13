<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessTelnyxWebhook;
use App\Services\TelnyxCallRecordingService;
use App\Services\TelnyxMessagingService;
use App\Services\TelnyxWebhookVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class TelnyxWebhookController extends Controller
{
    public function __construct(
        private TelnyxWebhookVerifier $verifier,
        private TelnyxMessagingService $messaging,
        private TelnyxCallRecordingService $recordingsService,
    ) {}

    public function messaging(Request $request): JsonResponse
    {
        return $this->receive($request, 'messaging');
    }

    public function voice(Request $request): JsonResponse
    {
        return $this->receive($request, 'voice');
    }

    public function recordings(Request $request): JsonResponse
    {
        return $this->receive($request, 'voice');
    }

    public function status(): JsonResponse
    {
        $ttl = max(30, (int) config('telnyx.contact_center.presence_ttl_seconds', 90));
        $endpointTableExists = DB::getSchemaBuilder()->hasTable('telnyx_agent_endpoints');

        return response()->json([
            'provider' => 'telnyx',
            'configured' => $this->messaging->isConfigured(),
            'enabled' => (bool) config('telnyx.enabled'),
            'sms_enabled' => (bool) config('telnyx.sms_enabled', false),
            'whatsapp_enabled' => (bool) config('telnyx.whatsapp_enabled', false),
            'voice_enabled' => (bool) config('telnyx.voice_enabled', false),
            'phone_number' => config('telnyx.phone_number'),
            'api_key_configured' => filled(config('telnyx.api_key')),
            'public_key_configured' => filled(config('telnyx.public_key')),
            'messaging_profile_configured' => filled(config('telnyx.messaging_profile_id')),
            'voice_connection_configured' => filled(config('telnyx.voice_connection_id')),
            'messaging_webhook_url' => url('/webhooks/telnyx/messaging'),
            'voice_webhook_url' => url('/webhooks/telnyx/voice'),
            'recording_webhook_url' => url('/webhooks/telnyx/recordings'),
            'contact_center_enabled' => (bool) config('telnyx.contact_center.enabled'),
            'contact_center_record_all_calls' => (bool) config('telnyx.contact_center.record_all_calls'),
            'webrtc_connection_configured' => filled(config('telnyx.contact_center.webrtc_connection_id')),
            'agent_phone_url' => url('/agent-phone'),
            'agent_endpoints_configured' => $endpointTableExists
                ? DB::table('telnyx_agent_endpoints')->where('active', true)->count()
                : 0,
            'agent_endpoints_available' => $endpointTableExists
                ? DB::table('telnyx_agent_endpoints')
                    ->where('active', true)
                    ->where('status', 'available')
                    ->whereNull('current_session_uuid')
                    ->where('last_seen_at', '>=', now()->subSeconds($ttl))
                    ->count()
                : 0,
            'recording_enabled' => (bool) config('telnyx.recording.enabled', false),
            'recording_ready' => $this->recordingsService->isReady(),
            'recording_encryption_key_configured' => filled(config('telnyx.recording.encryption_key')),
            'recording_customer_notice_enabled' => (bool) config('telnyx.recording.customer_notice_enabled', true),
            'recording_notice_version' => config('telnyx.recording.notice_version'),
            'recording_retention_days' => (int) config('telnyx.recording.retention_days', 90),
            'recording_privacy_policy_url' => url('/privacy-policy'),
            'legacy_twilio_runtime_enabled' => false,
            'legacy_360dialog_runtime_enabled' => false,
        ]);
    }

    private function receive(Request $request, string $channel): JsonResponse
    {
        try {
            $this->verifier->verify($request);
        } catch (RuntimeException $exception) {
            return response()->json(['received' => false, 'message' => $exception->getMessage()], 403);
        }

        $envelope = $request->json()->all();
        $data = (array) ($envelope['data'] ?? []);
        $eventId = trim((string) ($data['id'] ?? ''));
        $eventType = trim((string) ($data['event_type'] ?? ''));
        $payload = (array) ($data['payload'] ?? []);
        $providerId = trim((string) ($payload['id'] ?? $payload['call_control_id'] ?? $payload['call_session_id'] ?? $payload['call_leg_id'] ?? ''));

        if ($eventId === '' || $eventType === '') {
            return response()->json(['received' => false, 'message' => 'Invalid Telnyx webhook envelope.'], 422);
        }

        $existing = DB::table('telnyx_webhook_events')->where('event_id', $eventId)->first();
        $isNew = false;

        if (! $existing) {
            $inserted = DB::table('telnyx_webhook_events')->insertOrIgnore([
                'event_id' => $eventId,
                'event_type' => $eventType,
                'channel' => $channel,
                'provider_id' => $providerId ?: null,
                'direction' => $this->direction($payload),
                'status' => 'received',
                'payload' => json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'occurred_at' => $this->occurredAt($data['occurred_at'] ?? null),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $isNew = (bool) $inserted;
        }

        $row = DB::table('telnyx_webhook_events')->where('event_id', $eventId)->first();
        if (! $row) {
            return response()->json(['received' => false, 'message' => 'Telnyx event could not be stored.'], 500);
        }

        if ($isNew) {
            ProcessTelnyxWebhook::dispatch((int) $row->id);
        }

        return response()->json([
            'received' => true,
            'duplicate' => ! $isNew,
            'event_id' => $eventId,
        ], 202);
    }

    private function direction(array $payload): ?string
    {
        $direction = strtolower((string) ($payload['direction'] ?? ''));
        if ($direction === '') {
            return null;
        }

        return in_array($direction, ['incoming', 'inbound'], true) ? 'inbound' : 'outbound';
    }

    private function occurredAt(mixed $value): ?Carbon
    {
        try {
            return filled($value) ? Carbon::parse((string) $value) : now();
        } catch (Throwable) {
            return now();
        }
    }
}
