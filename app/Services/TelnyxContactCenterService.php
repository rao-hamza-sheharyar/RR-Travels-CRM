<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TelnyxContactCenterService
{
    public function __construct(
        private TelnyxCallControlClient $client,
        private TelnyxAgentSelector $agents,
        private OmnichannelActivityService $activities,
        private TelnyxCallRecordingService $recordings,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('telnyx.enabled')
            && (bool) config('telnyx.voice_enabled')
            && (bool) config('telnyx.contact_center.enabled');
    }

    public function startOutboundCall(
        object $lead,
        object $agent,
        ?string $note = null,
        bool $recordingRequested = false,
        bool $staffNoticeAcknowledged = false,
    ): object {
        $this->ensureReady();

        $recordingRequested = $recordingRequested
            || (bool) config('telnyx.contact_center.record_all_calls', false);
        if ($recordingRequested && ! $this->recordings->isReady()) {
            throw new RuntimeException('Secure Telnyx call recording is not fully configured.');
        }

        $sessionUuid = (string) Str::uuid();
        $endpoint = $this->agents->reserveForUser((int) $agent->id, $sessionUuid);

        if ($recordingRequested && $staffNoticeAcknowledged) {
            DB::table('telnyx_agent_endpoints')->where('id', $endpoint->id)->update([
                'recording_policy_version' => (string) config('telnyx.recording.notice_version'),
                'recording_policy_acknowledged_at' => now(),
                'updated_at' => now(),
            ]);
            $endpoint = DB::table('telnyx_agent_endpoints')->where('id', $endpoint->id)->first();
        }
        if ($recordingRequested && ! $this->agents->recordingPolicyReady($endpoint)) {
            $this->agents->release((int) $endpoint->id, 'offline');
            throw new RuntimeException('Staff recording policy acknowledgement is required before recorded calls.');
        }

        $customerPhone = $this->e164((string) ($lead->phone ?? ''), 'Customer phone number');
        $businessPhone = $this->e164((string) config('telnyx.phone_number'), 'Telnyx business number');
        $activity = $this->activities->record([
            'lead_id' => (int) $lead->id,
            'agent_id' => (int) $agent->id,
            'customer_id' => $lead->customer_id ?? null,
            'booking_id' => $lead->booking_id ?? null,
            'channel' => 'call',
            'direction' => 'outbound',
            'provider' => 'telnyx',
            'provider_sid' => $sessionUuid,
            'external_event_id' => $sessionUuid.':agent-ringing',
            'status' => 'agent_ringing',
            'sender' => $businessPhone,
            'recipient' => $customerPhone,
            'body' => $note ?: ($recordingRequested
                ? 'Telnyx contact-centre call initiated with recording notice'
                : 'Telnyx contact-centre call initiated'),
            'metadata' => [
                'contact_center_session_uuid' => $sessionUuid,
                'agent_endpoint_id' => $endpoint->id,
                'agent_endpoint_type' => $endpoint->endpoint_type,
                'recording_requested' => $recordingRequested,
            ],
        ]);

        DB::table('telnyx_call_sessions')->insert([
            'session_uuid' => $sessionUuid,
            'direction' => 'outbound',
            'status' => 'agent_ringing',
            'lead_id' => $lead->id,
            'activity_id' => $activity->id,
            'agent_id' => $agent->id,
            'agent_endpoint_id' => $endpoint->id,
            'customer_phone' => $customerPhone,
            'business_phone' => $businessPhone,
            'agent_destination' => $endpoint->sip_uri,
            'agent_endpoint_type' => $endpoint->endpoint_type,
            'recording_requested' => $recordingRequested,
            'staff_policy_acknowledged' => ! $recordingRequested || $this->agents->recordingPolicyReady($endpoint),
            'routing_started_at' => now(),
            'metadata' => json_encode(['excluded_endpoint_ids' => []]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $agentCall = $this->dialAgent($sessionUuid, $endpoint, false, null);
            DB::table('telnyx_call_sessions')->where('session_uuid', $sessionUuid)->update([
                'agent_call_control_id' => $agentCall['call_control_id'] ?? null,
                'provider_call_session_id' => $agentCall['call_session_id'] ?? null,
                'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $this->failSession($sessionUuid, $exception->getMessage());
            $this->agents->release((int) $endpoint->id, 'available');
            throw $exception;
        }

        return $activity;
    }

    public function handleVoiceEvent(
        string $eventType,
        array $data,
        array $payload,
        ?object $lead,
        ?object $activity,
    ): void {
        if (! $this->enabled()) {
            return;
        }

        $callControlId = trim((string) ($payload['call_control_id'] ?? ''));
        if ($callControlId === '') {
            return;
        }

        $session = $this->sessionForEvent($payload);
        if (! $session && $eventType === 'call.initiated' && $this->isInbound($payload)) {
            $session = $this->createInboundSession($payload, $lead, $activity);
        }
        if (! $session) {
            return;
        }

        match ($eventType) {
            'call.answered' => $this->handleAnswered($session, $callControlId),
            'call.gather.ended' => $this->handleNoticeCompleted($session),
            'call.bridged' => $this->handleBridged($session),
            'call.speak.ended' => $this->handleSpeakEnded($session),
            'call.hangup' => $this->handleHangup($session, $callControlId, $payload),
            default => null,
        };
    }

    private function createInboundSession(array $payload, ?object $lead, ?object $activity): object
    {
        $callControlId = trim((string) ($payload['call_control_id'] ?? ''));
        $existing = DB::table('telnyx_call_sessions')
            ->where('customer_call_control_id', $callControlId)
            ->first();
        if ($existing) {
            return $existing;
        }

        $sessionUuid = (string) Str::uuid();
        $endpoint = $this->agents->reserveAvailable(
            $lead?->assigned_agent_id ? (int) $lead->assigned_agent_id : null,
            $sessionUuid,
        );
        $recordingRequested = (bool) config('telnyx.contact_center.record_all_calls', false)
            && $endpoint
            && $this->recordings->isReady()
            && $this->agents->recordingPolicyReady($endpoint);
        $customerPhone = $this->phone($payload['from'] ?? null);
        $businessPhone = $this->phone($payload['to'] ?? null)
            ?: trim((string) config('telnyx.phone_number'));

        DB::table('telnyx_call_sessions')->insert([
            'session_uuid' => $sessionUuid,
            'direction' => 'inbound',
            'status' => $endpoint ? 'answering' : 'no_agent',
            'lead_id' => $lead?->id,
            'activity_id' => $activity?->id,
            'agent_id' => $endpoint?->user_id,
            'agent_endpoint_id' => $endpoint?->id,
            'customer_call_control_id' => $callControlId,
            'provider_call_session_id' => $payload['call_session_id'] ?? null,
            'customer_phone' => $customerPhone,
            'business_phone' => $businessPhone,
            'agent_destination' => $endpoint?->sip_uri,
            'agent_endpoint_type' => $endpoint?->endpoint_type,
            'recording_requested' => $recordingRequested,
            'staff_policy_acknowledged' => ! $recordingRequested || $this->agents->recordingPolicyReady($endpoint),
            'metadata' => json_encode(['excluded_endpoint_ids' => []]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($recordingRequested) {
            $this->registerInboundRecording($callControlId, $payload, $lead, $activity, $endpoint);
        }

        $this->client->answer($callControlId, [
            'client_state' => $this->clientState($sessionUuid, 'customer', 'inbound'),
            'command_id' => $this->commandId($sessionUuid, 'answer'),
        ]);

        return DB::table('telnyx_call_sessions')->where('session_uuid', $sessionUuid)->first();
    }

    private function handleAnswered(object $session, string $callControlId): void
    {
        if ($callControlId === (string) $session->agent_call_control_id) {
            DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
                'agent_answered_at' => now(),
                'status' => $session->direction === 'outbound' ? 'dialing_customer' : 'bridging',
                'updated_at' => now(),
            ]);
            $this->agents->markBusy($session->agent_endpoint_id, (string) $session->session_uuid);

            if ($session->direction === 'outbound' && blank($session->customer_call_control_id)) {
                $this->dialOutboundCustomer($session);
            }
            return;
        }

        if ($callControlId !== (string) $session->customer_call_control_id) {
            return;
        }

        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'customer_answered_at' => now(),
            'status' => $session->recording_requested ? 'customer_notice' : 'ready_to_bridge',
            'updated_at' => now(),
        ]);

        if ($session->status === 'no_agent' || ! $session->agent_endpoint_id) {
            $this->announceNoAgent($session);
            return;
        }

        if (! $session->recording_requested) {
            $session = DB::table('telnyx_call_sessions')->where('id', $session->id)->first();
            $session->direction === 'inbound'
                ? $this->dialReservedInboundAgent($session)
                : $this->bridgeOutbound($session);
        }
    }

    private function handleNoticeCompleted(object $session): void
    {
        if (! $session->recording_requested) {
            return;
        }

        $recording = DB::table('telnyx_call_recordings')
            ->where('call_control_id', $session->customer_call_control_id)
            ->first();
        $optedOut = (bool) ($recording?->customer_opted_out_at);

        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'customer_opted_out' => $optedOut,
            'customer_notice_completed_at' => now(),
            'status' => 'ready_to_bridge',
            'updated_at' => now(),
        ]);

        $session = DB::table('telnyx_call_sessions')->where('id', $session->id)->first();
        $session->direction === 'inbound'
            ? $this->dialReservedInboundAgent($session)
            : $this->bridgeOutbound($session);
    }

    private function dialOutboundCustomer(object $session): void
    {
        $customerCall = $this->client->dial([
            'to' => (string) $session->customer_phone,
            'from' => (string) $session->business_phone,
            'client_state' => $this->clientState((string) $session->session_uuid, 'customer', 'outbound'),
            'command_id' => $this->commandId((string) $session->session_uuid, 'dial-customer'),
        ]);

        $customerCallControlId = trim((string) ($customerCall['call_control_id'] ?? ''));
        if ($customerCallControlId === '') {
            throw new RuntimeException('Telnyx customer call did not return a call control ID.');
        }

        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'customer_call_control_id' => $customerCallControlId,
            'provider_call_session_id' => $customerCall['call_session_id'] ?? $session->provider_call_session_id,
            'status' => 'customer_ringing',
            'updated_at' => now(),
        ]);

        if ($session->recording_requested) {
            $lead = DB::table('crm_leads')->where('id', $session->lead_id)->first();
            $agent = DB::table('users')->where('id', $session->agent_id)->first();
            $activity = DB::table('lead_communication_activities')->where('id', $session->activity_id)->first();
            if ($lead && $agent) {
                $this->recordings->registerRequestedCall($customerCall, $lead, $agent, $activity, true);
            }
        }
    }

    private function dialReservedInboundAgent(object $session): void
    {
        if ($session->agent_call_control_id || ! $session->agent_endpoint_id) {
            return;
        }

        $endpoint = DB::table('telnyx_agent_endpoints')->where('id', $session->agent_endpoint_id)->first();
        if (! $endpoint || ! $endpoint->active) {
            $this->retryInboundAgent($session, $session->agent_endpoint_id ? [(int) $session->agent_endpoint_id] : []);
            return;
        }

        try {
            $agentCall = $this->dialAgent(
                (string) $session->session_uuid,
                $endpoint,
                true,
                (string) $session->customer_call_control_id,
            );
            DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
                'agent_call_control_id' => $agentCall['call_control_id'] ?? null,
                'routing_started_at' => now(),
                'status' => 'agent_ringing',
                'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $this->retryInboundAgent($session, [(int) $endpoint->id], $exception->getMessage());
        }
    }

    private function bridgeOutbound(object $session): void
    {
        if (! $session->agent_call_control_id || ! $session->customer_call_control_id || $session->bridged_at) {
            return;
        }

        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'status' => 'bridging',
            'updated_at' => now(),
        ]);

        $this->client->bridge(
            (string) $session->agent_call_control_id,
            (string) $session->customer_call_control_id,
            ['command_id' => $this->commandId((string) $session->session_uuid, 'bridge')],
        );
    }

    private function handleBridged(object $session): void
    {
        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'status' => 'bridged',
            'bridged_at' => $session->bridged_at ?: now(),
            'updated_at' => now(),
        ]);
        $this->agents->markBusy($session->agent_endpoint_id, (string) $session->session_uuid);
        $this->updateActivity($session, 'in_progress');
    }

    private function handleSpeakEnded(object $session): void
    {
        if ($session->status !== 'no_agent_announcement' || ! $session->customer_call_control_id) {
            return;
        }

        $this->client->hangup((string) $session->customer_call_control_id, [
            'command_id' => $this->commandId((string) $session->session_uuid, 'no-agent-hangup'),
        ]);
    }

    private function handleHangup(object $session, string $callControlId, array $payload): void
    {
        $leg = $callControlId === (string) $session->agent_call_control_id ? 'agent' : 'customer';
        $wasBridged = filled($session->bridged_at) || $session->status === 'bridged';

        if ($leg === 'agent' && $session->direction === 'inbound' && ! $wasBridged && ! $session->ended_at) {
            $excluded = $this->excludedEndpointIds($session);
            if ($session->agent_endpoint_id) {
                $excluded[] = (int) $session->agent_endpoint_id;
            }
            $this->agents->release($session->agent_endpoint_id, 'available');
            $this->retryInboundAgent($session, array_values(array_unique($excluded)), (string) ($payload['hangup_cause'] ?? 'Agent endpoint did not answer.'));
            return;
        }

        if ($leg === 'customer' && ! $wasBridged && $session->agent_call_control_id) {
            try {
                $this->client->hangup((string) $session->agent_call_control_id, [
                    'command_id' => $this->commandId((string) $session->session_uuid, 'customer-ended'),
                ]);
            } catch (Throwable) {
                // The agent leg may already be gone.
            }
        }

        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'status' => 'ended',
            'ended_at' => $session->ended_at ?: now(),
            'failure_reason' => $wasBridged ? null : (string) ($payload['hangup_cause'] ?? $session->failure_reason),
            'updated_at' => now(),
        ]);
        $this->agents->release($session->agent_endpoint_id, 'wrap_up');
        $this->updateActivity($session, $wasBridged ? 'completed' : 'failed');
    }

    private function retryInboundAgent(object $session, array $excludedEndpointIds, ?string $reason = null): void
    {
        $preferredAgent = $session->lead_id
            ? DB::table('crm_leads')->where('id', $session->lead_id)->value('assigned_agent_id')
            : null;
        $endpoint = $this->agents->reserveAvailable(
            $preferredAgent ? (int) $preferredAgent : null,
            (string) $session->session_uuid,
            $excludedEndpointIds,
        );

        if (! $endpoint) {
            DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
                'agent_id' => null,
                'agent_endpoint_id' => null,
                'agent_call_control_id' => null,
                'agent_destination' => null,
                'status' => 'no_agent',
                'failure_reason' => $reason ?: 'No available Telnyx agent endpoint.',
                'metadata' => json_encode(['excluded_endpoint_ids' => $excludedEndpointIds]),
                'updated_at' => now(),
            ]);
            $fresh = DB::table('telnyx_call_sessions')->where('id', $session->id)->first();
            $this->announceNoAgent($fresh);
            return;
        }

        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'agent_id' => $endpoint->user_id,
            'agent_endpoint_id' => $endpoint->id,
            'agent_call_control_id' => null,
            'agent_destination' => $endpoint->sip_uri,
            'agent_endpoint_type' => $endpoint->endpoint_type,
            'status' => 'ready_to_route',
            'failure_reason' => $reason,
            'metadata' => json_encode(['excluded_endpoint_ids' => $excludedEndpointIds]),
            'updated_at' => now(),
        ]);

        $this->dialReservedInboundAgent(DB::table('telnyx_call_sessions')->where('id', $session->id)->first());
    }

    private function announceNoAgent(object $session): void
    {
        if (! $session->customer_call_control_id || $session->ended_at || $session->status === 'no_agent_announcement') {
            return;
        }

        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'status' => 'no_agent_announcement',
            'updated_at' => now(),
        ]);

        $this->client->speak(
            (string) $session->customer_call_control_id,
            (string) config(
                'telnyx.contact_center.no_agent_message',
                'Thank you for calling R R Travels Limited. All of our agents are currently busy. Please call again shortly or contact us on WhatsApp.'
            ),
            ['command_id' => $this->commandId((string) $session->session_uuid, 'no-agent-message')],
        );
    }

    private function dialAgent(string $sessionUuid, object $endpoint, bool $bridgeOnAnswer, ?string $linkTo): array
    {
        $payload = [
            'to' => (string) $endpoint->sip_uri,
            'from' => $this->e164((string) config('telnyx.phone_number'), 'Telnyx business number'),
            'client_state' => $this->clientState($sessionUuid, 'agent', $bridgeOnAnswer ? 'inbound' : 'outbound'),
            'command_id' => $this->commandId($sessionUuid, 'dial-agent-'.(int) $endpoint->id),
            'bridge_on_answer' => $bridgeOnAnswer,
        ];
        if ($bridgeOnAnswer) {
            $payload['link_to'] = $linkTo;
            $payload['prevent_double_bridge'] = true;
        }

        $call = $this->client->dial($payload);
        if (blank($call['call_control_id'] ?? null)) {
            throw new RuntimeException('Telnyx agent call did not return a call control ID.');
        }

        return $call;
    }

    private function registerInboundRecording(
        string $callControlId,
        array $payload,
        ?object $lead,
        ?object $activity,
        object $endpoint,
    ): void {
        $now = now();
        DB::table('telnyx_call_recordings')->updateOrInsert(
            ['call_control_id' => $callControlId],
            [
                'call_leg_id' => $payload['call_leg_id'] ?? null,
                'call_session_id' => $payload['call_session_id'] ?? null,
                'activity_id' => $activity?->id,
                'lead_id' => $lead?->id,
                'agent_id' => $endpoint->user_id,
                'customer_id' => $lead?->customer_id,
                'booking_id' => $lead?->booking_id,
                'direction' => 'inbound',
                'status' => 'requested',
                'format' => (string) config('telnyx.recording.format', 'mp3'),
                'channels' => (string) config('telnyx.recording.channels', 'dual'),
                'recording_track' => (string) config('telnyx.recording.track', 'both'),
                'staff_notice_acknowledged' => true,
                'staff_notice_acknowledged_by' => $endpoint->user_id,
                'staff_notice_acknowledged_at' => $endpoint->recording_policy_acknowledged_at ?: $now,
                'notice_version' => (string) config('telnyx.recording.notice_version'),
                'notice_text_sha256' => hash('sha256', (string) config('telnyx.recording.customer_notice_text')),
                'customer_opt_out_digit' => (string) config('telnyx.recording.customer_opt_out_digit', '9'),
                'retention_until' => $now->copy()->addDays(max(1, (int) config('telnyx.recording.retention_days', 90))),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    private function sessionForEvent(array $payload): ?object
    {
        $callControlId = trim((string) ($payload['call_control_id'] ?? ''));
        if ($callControlId !== '') {
            $session = DB::table('telnyx_call_sessions')
                ->where('customer_call_control_id', $callControlId)
                ->orWhere('agent_call_control_id', $callControlId)
                ->first();
            if ($session) {
                return $session;
            }
        }

        $state = $this->decodeClientState((string) ($payload['client_state'] ?? ''));
        $sessionUuid = trim((string) ($state['session_uuid'] ?? ''));

        return $sessionUuid !== ''
            ? DB::table('telnyx_call_sessions')->where('session_uuid', $sessionUuid)->first()
            : null;
    }

    private function clientState(string $sessionUuid, string $leg, string $direction): string
    {
        return base64_encode(json_encode([
            'session_uuid' => $sessionUuid,
            'leg' => $leg,
            'direction' => $direction,
            'provider' => 'telnyx',
        ], JSON_UNESCAPED_SLASHES));
    }

    private function decodeClientState(string $encoded): array
    {
        if ($encoded === '') {
            return [];
        }

        $decoded = base64_decode($encoded, true);
        if (! is_string($decoded)) {
            return [];
        }

        $state = json_decode($decoded, true);

        return is_array($state) ? $state : [];
    }

    private function isInbound(array $payload): bool
    {
        return in_array(strtolower((string) ($payload['direction'] ?? '')), ['incoming', 'inbound'], true);
    }

    private function phone(mixed $value): ?string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                $value = $value[0] ?? null;
            }
            if (is_array($value)) {
                return $value['phone_number'] ?? $value['number'] ?? null;
            }
        }

        return is_string($value) ? $value : null;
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

    private function excludedEndpointIds(object $session): array
    {
        $metadata = json_decode((string) ($session->metadata ?? '{}'), true);
        $ids = is_array($metadata) ? ($metadata['excluded_endpoint_ids'] ?? []) : [];

        return array_values(array_unique(array_map('intval', is_array($ids) ? $ids : [])));
    }

    private function commandId(string $sessionUuid, string $action): string
    {
        return substr(hash('sha256', 'rr-travels:'.$sessionUuid.':'.$action), 0, 36);
    }

    private function updateActivity(object $session, string $status): void
    {
        if (! $session->activity_id) {
            return;
        }

        DB::table('lead_communication_activities')->where('id', $session->activity_id)->update([
            'status' => $status,
            'updated_at' => now(),
        ]);
    }

    private function failSession(string $sessionUuid, string $reason): void
    {
        DB::table('telnyx_call_sessions')->where('session_uuid', $sessionUuid)->update([
            'status' => 'failed',
            'failure_reason' => mb_substr($reason, 0, 5000),
            'ended_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function ensureReady(): void
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Telnyx contact-centre routing is disabled.');
        }
        foreach (['api_key', 'phone_number', 'voice_connection_id'] as $key) {
            if (blank(config('telnyx.'.$key))) {
                throw new RuntimeException('Telnyx contact-centre configuration is incomplete: '.$key.'.');
            }
        }
    }
}
