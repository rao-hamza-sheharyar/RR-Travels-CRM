<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TelnyxAdvancedContactCenterService
{
    public function __construct(private TelnyxCallControlClient $client) {}

    public function enabled(): bool
    {
        return (bool) config('telnyx.enabled')
            && (bool) config('telnyx.voice_enabled')
            && (bool) config('telnyx.contact_center.enabled')
            && (bool) config('telnyx.contact_center.parallel_ring_enabled')
            && ! (bool) config('telnyx.contact_center.record_all_calls');
    }

    /** Return true when this event belongs to the parallel-ring flow. */
    public function handleVoiceEvent(string $eventType, array $data, array $payload, ?object $lead, ?object $activity): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $session = $this->sessionForEvent($payload);
        if (! $session && $eventType === 'call.initiated' && $this->isInbound($payload)) {
            $session = $this->createInboundSession($payload, $lead, $activity);
        }
        if (! $session || ($session->direction ?? null) !== 'inbound') {
            return false;
        }

        match ($eventType) {
            'call.answered' => $this->answered($session, $payload),
            'call.bridged' => $this->bridged($session),
            'call.hangup' => $this->hangup($session, $payload),
            'call.speak.ended' => $this->speakEnded($session),
            default => null,
        };

        return true;
    }

    public function startAssistedTransfer(string $sessionUuid, int $sourceUserId, int $targetUserId, ?string $ip = null): object
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Telnyx contact centre is not enabled.');
        }
        if ($sourceUserId === $targetUserId) {
            throw new RuntimeException('Choose a different agent for the transfer.');
        }

        $reserved = DB::transaction(function () use ($sessionUuid, $sourceUserId, $targetUserId, $ip): array {
            $session = DB::table('telnyx_call_sessions')->where('session_uuid', $sessionUuid)->lockForUpdate()->first();
            if (! $session || $session->ended_at) {
                throw new RuntimeException('The call is no longer active.');
            }
            if ((int) $session->agent_id !== $sourceUserId || $session->status !== 'bridged') {
                throw new RuntimeException('Only the connected agent can transfer this call.');
            }
            if (DB::table('telnyx_call_transfers')->where('session_uuid', $sessionUuid)->whereIn('status', ['ringing', 'answered', 'bridging'])->exists()) {
                throw new RuntimeException('A transfer is already in progress.');
            }

            $this->expireStaleEndpoints();
            $endpoint = $this->eligibleEndpoints()->where('endpoints.user_id', $targetUserId)->lockForUpdate()->select('endpoints.*')->first();
            if (! $endpoint) {
                throw new RuntimeException('The selected agent is not online and available.');
            }
            if (! $this->claimEndpoint((int) $endpoint->id, $sessionUuid)) {
                throw new RuntimeException('The selected agent became unavailable.');
            }

            $transferId = DB::table('telnyx_call_transfers')->insertGetId([
                'session_uuid' => $sessionUuid,
                'from_agent_id' => $sourceUserId,
                'to_agent_id' => $targetUserId,
                'to_endpoint_id' => $endpoint->id,
                'status' => 'ringing',
                'source_call_control_id' => $session->agent_call_control_id,
                'requested_by_ip' => $ip,
                'requested_at' => now(),
                'metadata' => json_encode([
                    'source_endpoint_id' => $session->agent_endpoint_id,
                    'source_destination' => $session->agent_destination,
                    'source_endpoint_type' => $session->agent_endpoint_type,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $legId = DB::table('telnyx_call_ring_legs')->insertGetId([
                'session_uuid' => $sessionUuid,
                'agent_endpoint_id' => $endpoint->id,
                'agent_id' => $targetUserId,
                'transfer_id' => $transferId,
                'kind' => 'transfer',
                'status' => 'queued',
                'ringing_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return compact('session', 'endpoint', 'transferId', 'legId');
        }, 3);

        try {
            $call = $this->dialEndpoint($reserved['session']->session_uuid, $reserved['endpoint'], 'transfer-agent', $reserved['legId']);
            DB::table('telnyx_call_ring_legs')->where('id', $reserved['legId'])->update([
                'status' => 'ringing',
                'call_control_id' => $call['call_control_id'] ?? null,
                'call_session_id' => $call['call_session_id'] ?? null,
                'updated_at' => now(),
            ]);
            DB::table('telnyx_call_transfers')->where('id', $reserved['transferId'])->update([
                'target_call_control_id' => $call['call_control_id'] ?? null,
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            $this->failTransfer($reserved['transferId'], $e->getMessage());
            throw $e;
        }

        return DB::table('telnyx_call_transfers')->where('id', $reserved['transferId'])->first();
    }

    public function transferTargets(int $currentUserId): array
    {
        $this->expireStaleEndpoints();

        return DB::table('telnyx_agent_endpoints as endpoints')
            ->join('users', 'users.id', '=', 'endpoints.user_id')
            ->where('endpoints.active', true)
            ->whereNotNull('endpoints.sip_uri')
            ->where('users.status', 'Active')
            ->whereIn('users.role', $this->ringRoles())
            ->where('users.id', '<>', $currentUserId)
            ->orderBy('users.name')
            ->get(['users.id as user_id', 'users.name', 'users.role', 'endpoints.status', 'endpoints.last_seen_at'])
            ->map(fn (object $row): array => [
                'user_id' => (int) $row->user_id,
                'name' => (string) $row->name,
                'role' => (string) $row->role,
                'status' => (string) $row->status,
                'available' => $row->status === 'available',
            ])->all();
    }

    private function createInboundSession(array $payload, ?object $lead, ?object $activity): object
    {
        $callId = trim((string) ($payload['call_control_id'] ?? ''));
        if ($callId === '') {
            throw new RuntimeException('Inbound call control ID is missing.');
        }
        $existing = DB::table('telnyx_call_sessions')->where('customer_call_control_id', $callId)->first();
        if ($existing) {
            return $existing;
        }

        $uuid = (string) Str::uuid();
        DB::table('telnyx_call_sessions')->insert([
            'session_uuid' => $uuid,
            'direction' => 'inbound',
            'status' => 'answering',
            'lead_id' => $lead?->id,
            'activity_id' => $activity?->id,
            'customer_call_control_id' => $callId,
            'provider_call_session_id' => $payload['call_session_id'] ?? null,
            'customer_phone' => $this->phone($payload['from'] ?? null),
            'business_phone' => $this->phone($payload['to'] ?? null) ?: config('telnyx.phone_number'),
            'recording_requested' => false,
            'staff_policy_acknowledged' => true,
            'metadata' => json_encode(['routing_mode' => 'parallel_ring']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->client->answer($callId, [
            'client_state' => $this->state($uuid, 'customer'),
            'command_id' => (string) Str::uuid(),
        ]);

        return DB::table('telnyx_call_sessions')->where('session_uuid', $uuid)->first();
    }

    private function answered(object $session, array $payload): void
    {
        $callId = trim((string) ($payload['call_control_id'] ?? ''));
        if ($callId === (string) $session->customer_call_control_id) {
            DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
                'customer_answered_at' => now(),
                'status' => 'ringing_group',
                'updated_at' => now(),
            ]);
            $this->startRingGroup(DB::table('telnyx_call_sessions')->where('id', $session->id)->first());
            return;
        }

        $leg = $this->ringLegForPayload($payload);
        if (! $leg || $leg->session_uuid !== $session->session_uuid) {
            return;
        }
        if ($leg->kind === 'transfer') {
            $this->answerTransfer($session, $leg, $callId);
            return;
        }
        $this->claimWinner($session, $leg, $callId);
    }

    private function startRingGroup(object $session): void
    {
        $preferred = $session->lead_id
            ? DB::table('crm_leads')->where('id', $session->lead_id)->value('assigned_agent_id')
            : null;
        $endpoints = $this->reserveGroup($session->session_uuid, $preferred ? (int) $preferred : null);
        if ($endpoints === []) {
            $this->announceNoAgent($session, 'No online agents were available.');
            return;
        }

        foreach ($endpoints as $endpoint) {
            $legId = DB::table('telnyx_call_ring_legs')->insertGetId([
                'session_uuid' => $session->session_uuid,
                'agent_endpoint_id' => $endpoint->id,
                'agent_id' => $endpoint->user_id,
                'kind' => 'inbound',
                'status' => 'queued',
                'ringing_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            try {
                $call = $this->dialEndpoint($session->session_uuid, $endpoint, 'ring-agent', $legId);
                DB::table('telnyx_call_ring_legs')->where('id', $legId)->update([
                    'status' => 'ringing',
                    'call_control_id' => $call['call_control_id'] ?? null,
                    'call_session_id' => $call['call_session_id'] ?? null,
                    'updated_at' => now(),
                ]);
            } catch (Throwable $e) {
                DB::table('telnyx_call_ring_legs')->where('id', $legId)->update([
                    'status' => 'failed',
                    'failure_reason' => $e->getMessage(),
                    'ended_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->releaseEndpoint((int) $endpoint->id, 'available');
            }
        }

        if (! DB::table('telnyx_call_ring_legs')->where('session_uuid', $session->session_uuid)->where('kind', 'inbound')->whereIn('status', ['queued', 'ringing'])->exists()) {
            $this->announceNoAgent($session, 'Agent calls could not be initiated.');
        }
    }

    private function claimWinner(object $session, object $leg, string $callId): void
    {
        $result = DB::transaction(function () use ($session, $leg, $callId): array {
            $fresh = DB::table('telnyx_call_sessions')->where('id', $session->id)->lockForUpdate()->first();
            $freshLeg = DB::table('telnyx_call_ring_legs')->where('id', $leg->id)->lockForUpdate()->first();
            if (! $fresh || ! $freshLeg || $fresh->ended_at) {
                return ['won' => false, 'others' => []];
            }
            if ($fresh->agent_call_control_id && $fresh->agent_call_control_id !== $callId) {
                return ['won' => false, 'others' => []];
            }

            DB::table('telnyx_call_ring_legs')->where('id', $freshLeg->id)->update([
                'status' => 'answered',
                'call_control_id' => $callId,
                'answered_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('telnyx_call_sessions')->where('id', $fresh->id)->update([
                'agent_id' => $freshLeg->agent_id,
                'agent_endpoint_id' => $freshLeg->agent_endpoint_id,
                'agent_call_control_id' => $callId,
                'agent_destination' => DB::table('telnyx_agent_endpoints')->where('id', $freshLeg->agent_endpoint_id)->value('sip_uri'),
                'agent_endpoint_type' => DB::table('telnyx_agent_endpoints')->where('id', $freshLeg->agent_endpoint_id)->value('endpoint_type'),
                'agent_answered_at' => now(),
                'status' => 'bridging',
                'updated_at' => now(),
            ]);
            DB::table('telnyx_agent_endpoints')->where('id', $freshLeg->agent_endpoint_id)->update([
                'status' => 'busy',
                'current_session_uuid' => $fresh->session_uuid,
                'updated_at' => now(),
            ]);

            $others = DB::table('telnyx_call_ring_legs')
                ->where('session_uuid', $fresh->session_uuid)
                ->where('kind', 'inbound')
                ->where('id', '<>', $freshLeg->id)
                ->whereIn('status', ['queued', 'ringing', 'answered'])
                ->get(['id', 'call_control_id', 'agent_endpoint_id']);
            if ($others->isNotEmpty()) {
                DB::table('telnyx_call_ring_legs')->whereIn('id', $others->pluck('id'))->update([
                    'status' => 'cancelled',
                    'ended_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return ['won' => true, 'others' => $others->all()];
        }, 3);

        if (! $result['won']) {
            $this->safeHangup($callId);
            $this->releaseEndpoint((int) $leg->agent_endpoint_id, 'available');
            return;
        }
        foreach ($result['others'] as $other) {
            $this->safeHangup((string) ($other->call_control_id ?? ''));
            $this->releaseEndpoint((int) $other->agent_endpoint_id, 'available');
        }

        try {
            $this->client->bridge($callId, (string) $session->customer_call_control_id, ['command_id' => (string) Str::uuid()]);
        } catch (Throwable $e) {
            $this->endSession($session, $e->getMessage());
        }
    }

    private function answerTransfer(object $session, object $leg, string $callId): void
    {
        $transfer = DB::transaction(function () use ($session, $leg, $callId): ?object {
            $row = DB::table('telnyx_call_transfers')->where('id', $leg->transfer_id)->lockForUpdate()->first();
            $fresh = DB::table('telnyx_call_sessions')->where('id', $session->id)->lockForUpdate()->first();
            if (! $row || ! $fresh || $fresh->ended_at || $row->status !== 'ringing') {
                return null;
            }
            DB::table('telnyx_call_ring_legs')->where('id', $leg->id)->update([
                'status' => 'answered', 'call_control_id' => $callId, 'answered_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('telnyx_call_transfers')->where('id', $row->id)->update([
                'status' => 'bridging', 'target_call_control_id' => $callId, 'answered_at' => now(), 'updated_at' => now(),
            ]);
            return DB::table('telnyx_call_transfers')->where('id', $row->id)->first();
        }, 3);

        if (! $transfer) {
            $this->safeHangup($callId);
            $this->releaseEndpoint((int) $leg->agent_endpoint_id, 'available');
            return;
        }

        try {
            $this->client->bridge($callId, (string) $session->customer_call_control_id, ['command_id' => (string) Str::uuid()]);
            $metadata = json_decode((string) $transfer->metadata, true) ?: [];
            DB::transaction(function () use ($session, $transfer, $leg, $callId, $metadata): void {
                DB::table('telnyx_call_transfers')->where('id', $transfer->id)->update([
                    'status' => 'completed', 'completed_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
                    'agent_id' => $transfer->to_agent_id,
                    'agent_endpoint_id' => $leg->agent_endpoint_id,
                    'agent_call_control_id' => $callId,
                    'agent_destination' => DB::table('telnyx_agent_endpoints')->where('id', $leg->agent_endpoint_id)->value('sip_uri'),
                    'agent_endpoint_type' => DB::table('telnyx_agent_endpoints')->where('id', $leg->agent_endpoint_id)->value('endpoint_type'),
                    'status' => 'bridged',
                    'updated_at' => now(),
                ]);
                DB::table('telnyx_agent_endpoints')->where('id', $leg->agent_endpoint_id)->update([
                    'status' => 'busy', 'current_session_uuid' => $session->session_uuid, 'updated_at' => now(),
                ]);
            }, 3);
            $this->safeHangup((string) $transfer->source_call_control_id);
            if (! empty($metadata['source_endpoint_id'])) {
                $this->releaseEndpoint((int) $metadata['source_endpoint_id'], 'wrap_up');
            }
        } catch (Throwable $e) {
            $this->safeHangup($callId);
            $this->failTransfer((int) $transfer->id, $e->getMessage());
        }
    }

    private function bridged(object $session): void
    {
        if ($session->ended_at) {
            return;
        }
        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'status' => 'bridged',
            'bridged_at' => $session->bridged_at ?: now(),
            'updated_at' => now(),
        ]);
        $this->updateActivity($session, 'in_progress');
    }

    private function hangup(object $session, array $payload): void
    {
        $callId = trim((string) ($payload['call_control_id'] ?? ''));
        if ($callId === (string) $session->customer_call_control_id) {
            $this->endSession($session, (string) ($payload['hangup_cause'] ?? 'Customer ended the call.'));
            return;
        }

        $leg = $this->ringLegForPayload($payload);
        if (! $leg) {
            if ($callId === (string) $session->agent_call_control_id) {
                $this->endSession($session, (string) ($payload['hangup_cause'] ?? 'Agent ended the call.'));
            }
            return;
        }

        if ($leg->kind === 'transfer') {
            $transfer = DB::table('telnyx_call_transfers')->where('id', $leg->transfer_id)->first();
            if ($transfer && $transfer->status !== 'completed') {
                $this->failTransfer((int) $transfer->id, (string) ($payload['hangup_cause'] ?? 'Target agent did not answer.'));
            } elseif ($transfer && $transfer->status === 'completed' && $callId === (string) $session->agent_call_control_id) {
                $this->endSession($session, (string) ($payload['hangup_cause'] ?? 'Agent ended the call.'));
            }
            return;
        }

        DB::table('telnyx_call_ring_legs')->where('id', $leg->id)->update([
            'status' => 'ended', 'ended_at' => now(), 'failure_reason' => $payload['hangup_cause'] ?? null, 'updated_at' => now(),
        ]);
        $this->releaseEndpoint((int) $leg->agent_endpoint_id, $callId === (string) $session->agent_call_control_id ? 'wrap_up' : 'available');

        $fresh = DB::table('telnyx_call_sessions')->where('id', $session->id)->first();
        if ($callId === (string) $fresh->agent_call_control_id) {
            $this->endSession($fresh, (string) ($payload['hangup_cause'] ?? 'Agent ended the call.'));
        } elseif (! $fresh->agent_call_control_id
            && ! DB::table('telnyx_call_ring_legs')->where('session_uuid', $fresh->session_uuid)->where('kind', 'inbound')->whereIn('status', ['queued', 'ringing', 'answered'])->exists()) {
            $this->announceNoAgent($fresh, 'No agent answered the call.');
        }
    }

    private function speakEnded(object $session): void
    {
        if ($session->status !== 'no_agent_announcement' || ! $session->customer_call_control_id) {
            return;
        }
        $this->safeHangup((string) $session->customer_call_control_id);
    }

    private function announceNoAgent(object $session, string $reason): void
    {
        DB::table('telnyx_call_sessions')->where('id', $session->id)->update([
            'status' => 'no_agent_announcement', 'failure_reason' => $reason, 'updated_at' => now(),
        ]);
        $this->client->speak((string) $session->customer_call_control_id, (string) config('telnyx.contact_center.no_agent_message'), [
            'command_id' => (string) Str::uuid(),
        ]);
    }

    private function endSession(object $session, string $reason): void
    {
        $fresh = DB::table('telnyx_call_sessions')->where('id', $session->id)->first();
        if (! $fresh || $fresh->ended_at) {
            return;
        }
        DB::table('telnyx_call_sessions')->where('id', $fresh->id)->update([
            'status' => 'ended',
            'ended_at' => now(),
            'failure_reason' => $fresh->bridged_at ? null : $reason,
            'updated_at' => now(),
        ]);
        $legs = DB::table('telnyx_call_ring_legs')->where('session_uuid', $fresh->session_uuid)->get();
        foreach ($legs as $leg) {
            if ($leg->call_control_id && $leg->call_control_id !== $fresh->agent_call_control_id) {
                $this->safeHangup((string) $leg->call_control_id);
            }
            $this->releaseEndpoint((int) $leg->agent_endpoint_id, $leg->call_control_id === $fresh->agent_call_control_id ? 'wrap_up' : 'available');
        }
        DB::table('telnyx_call_ring_legs')->where('session_uuid', $fresh->session_uuid)->whereNull('ended_at')->update([
            'status' => 'ended', 'ended_at' => now(), 'updated_at' => now(),
        ]);
        $this->updateActivity($fresh, $fresh->bridged_at ? 'completed' : 'failed');
    }

    private function reserveGroup(string $uuid, ?int $preferred): array
    {
        return DB::transaction(function () use ($uuid, $preferred): array {
            $this->expireStaleEndpoints();
            $query = $this->eligibleEndpoints()->lockForUpdate();
            if ($preferred) {
                $query->orderByRaw('CASE WHEN endpoints.user_id = ? THEN 0 ELSE 1 END', [$preferred]);
            }
            $rows = $query->orderBy('endpoints.priority')
                ->orderByRaw('COALESCE(endpoints.last_call_ended_at, endpoints.created_at) ASC')
                ->limit(max(1, (int) config('telnyx.contact_center.ring_group_max_agents', 20)))
                ->select('endpoints.*')->get();
            $reserved = [];
            foreach ($rows as $row) {
                if ($this->claimEndpoint((int) $row->id, $uuid)) {
                    $reserved[] = DB::table('telnyx_agent_endpoints')->where('id', $row->id)->first();
                }
            }
            return $reserved;
        }, 3);
    }

    private function claimEndpoint(int $id, string $uuid): bool
    {
        return DB::table('telnyx_agent_endpoints')->where('id', $id)
            ->where('status', 'available')->whereNull('current_session_uuid')->update([
                'status' => 'ringing', 'current_session_uuid' => $uuid, 'last_call_started_at' => now(), 'updated_at' => now(),
            ]) === 1;
    }

    private function eligibleEndpoints()
    {
        $ttl = max(30, (int) config('telnyx.contact_center.presence_ttl_seconds', 90));
        return DB::table('telnyx_agent_endpoints as endpoints')
            ->join('users', 'users.id', '=', 'endpoints.user_id')
            ->where('endpoints.active', true)
            ->where('endpoints.status', 'available')
            ->whereNull('endpoints.current_session_uuid')
            ->whereNotNull('endpoints.sip_uri')
            ->where('endpoints.last_seen_at', '>=', now()->subSeconds($ttl))
            ->whereIn('users.role', $this->ringRoles())
            ->where('users.status', 'Active');
    }

    private function expireStaleEndpoints(): void
    {
        $ttl = max(30, (int) config('telnyx.contact_center.presence_ttl_seconds', 90));
        DB::table('telnyx_agent_endpoints')->where('status', 'available')->whereNull('current_session_uuid')
            ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subSeconds($ttl)))
            ->update(['status' => 'offline', 'updated_at' => now()]);
    }

    private function ringRoles(): array
    {
        $roles = config('telnyx.contact_center.ring_roles', ['Agent']);
        return is_array($roles) && $roles !== [] ? array_values($roles) : ['Agent'];
    }

    private function dialEndpoint(string $uuid, object $endpoint, string $leg, int $legId): array
    {
        $call = $this->client->dial([
            'to' => (string) $endpoint->sip_uri,
            'from' => $this->e164((string) config('telnyx.phone_number'), 'Telnyx business number'),
            'client_state' => $this->state($uuid, $leg, $legId, (int) $endpoint->id),
            'command_id' => (string) Str::uuid(),
            'timeout_secs' => max(10, min(60, (int) config('telnyx.contact_center.ring_timeout_seconds', 25))),
        ]);
        if (blank($call['call_control_id'] ?? null)) {
            throw new RuntimeException('Telnyx agent call did not return a call control ID.');
        }
        return $call;
    }

    private function ringLegForPayload(array $payload): ?object
    {
        $callId = trim((string) ($payload['call_control_id'] ?? ''));
        $leg = $callId !== '' ? DB::table('telnyx_call_ring_legs')->where('call_control_id', $callId)->first() : null;
        if ($leg) {
            return $leg;
        }
        $state = $this->decodeState((string) ($payload['client_state'] ?? ''));
        $legId = (int) ($state['ring_leg_id'] ?? 0);
        if (! $legId) {
            return null;
        }
        $leg = DB::table('telnyx_call_ring_legs')->where('id', $legId)->first();
        if ($leg && $callId !== '' && blank($leg->call_control_id)) {
            DB::table('telnyx_call_ring_legs')->where('id', $leg->id)->update(['call_control_id' => $callId, 'updated_at' => now()]);
            $leg->call_control_id = $callId;
        }
        return $leg;
    }

    private function sessionForEvent(array $payload): ?object
    {
        $callId = trim((string) ($payload['call_control_id'] ?? ''));
        if ($callId !== '') {
            $session = DB::table('telnyx_call_sessions')->where('customer_call_control_id', $callId)->orWhere('agent_call_control_id', $callId)->first();
            if ($session) {
                return $session;
            }
            $uuid = DB::table('telnyx_call_ring_legs')->where('call_control_id', $callId)->value('session_uuid');
            if ($uuid) {
                return DB::table('telnyx_call_sessions')->where('session_uuid', $uuid)->first();
            }
        }
        $state = $this->decodeState((string) ($payload['client_state'] ?? ''));
        $uuid = trim((string) ($state['session_uuid'] ?? ''));
        return $uuid !== '' ? DB::table('telnyx_call_sessions')->where('session_uuid', $uuid)->first() : null;
    }

    private function failTransfer(int $id, string $reason): void
    {
        $row = DB::table('telnyx_call_transfers')->where('id', $id)->first();
        if (! $row || in_array($row->status, ['completed', 'failed', 'cancelled'], true)) {
            return;
        }
        DB::table('telnyx_call_transfers')->where('id', $id)->update([
            'status' => 'failed', 'failed_at' => now(), 'failure_reason' => $reason, 'updated_at' => now(),
        ]);
        DB::table('telnyx_call_ring_legs')->where('transfer_id', $id)->update([
            'status' => 'failed', 'ended_at' => now(), 'failure_reason' => $reason, 'updated_at' => now(),
        ]);
        if ($row->to_endpoint_id) {
            $this->releaseEndpoint((int) $row->to_endpoint_id, 'available');
        }
    }

    private function releaseEndpoint(int $id, string $status): void
    {
        DB::table('telnyx_agent_endpoints')->where('id', $id)->update([
            'status' => $status, 'current_session_uuid' => null, 'last_call_ended_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function safeHangup(string $callId): void
    {
        if ($callId === '') {
            return;
        }
        try {
            $this->client->hangup($callId, ['command_id' => (string) Str::uuid()]);
        } catch (Throwable) {
            // Another webhook may have ended this leg first.
        }
    }

    private function updateActivity(object $session, string $status): void
    {
        if ($session->activity_id) {
            DB::table('lead_communication_activities')->where('id', $session->activity_id)->update(['status' => $status, 'updated_at' => now()]);
        }
    }

    private function state(string $uuid, string $leg, ?int $legId = null, ?int $endpointId = null): string
    {
        return base64_encode(json_encode([
            'session_uuid' => $uuid, 'leg' => $leg, 'ring_leg_id' => $legId, 'endpoint_id' => $endpointId, 'provider' => 'telnyx',
        ], JSON_UNESCAPED_SLASHES));
    }

    private function decodeState(string $encoded): array
    {
        $decoded = base64_decode($encoded, true);
        $data = is_string($decoded) ? json_decode($decoded, true) : null;
        return is_array($data) ? $data : [];
    }

    private function isInbound(array $payload): bool
    {
        return in_array(strtolower((string) ($payload['direction'] ?? '')), ['incoming', 'inbound'], true);
    }

    private function phone(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = array_is_list($value) ? ($value[0] ?? null) : $value;
            if (is_array($value)) {
                return $value['phone_number'] ?? $value['number'] ?? null;
            }
        }
        return is_string($value) ? $value : null;
    }

    private function e164(string $phone, string $label): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?: '';
        $digits = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
        $normalized = '+'.$digits;
        if ($digits === '' || str_starts_with($digits, '0') || ! preg_match('/^\+[1-9]\d{7,14}$/', $normalized)) {
            throw new RuntimeException($label.' must be in E.164 format.');
        }
        return $normalized;
    }
}
