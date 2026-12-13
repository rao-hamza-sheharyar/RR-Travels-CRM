<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class TelnyxAgentSelector
{
    public function reserveForUser(int $userId, string $sessionUuid): object
    {
        $endpoint = $this->reserve($sessionUuid, $userId, []);
        if (! $endpoint) {
            throw new RuntimeException('Your Telnyx WebRTC or SIP endpoint is not online and available.');
        }

        return $endpoint;
    }

    public function reserveAvailable(?int $preferredUserId, string $sessionUuid, array $excludeEndpointIds = []): ?object
    {
        if ($preferredUserId) {
            $preferred = $this->reserve($sessionUuid, $preferredUserId, $excludeEndpointIds);
            if ($preferred) {
                return $preferred;
            }
        }

        return $this->reserve($sessionUuid, null, $excludeEndpointIds);
    }

    public function peekAvailableUserId(?int $preferredUserId = null): ?int
    {
        if ($preferredUserId) {
            $preferred = $this->eligibleQuery()
                ->where('endpoints.user_id', $preferredUserId)
                ->value('endpoints.user_id');
            if ($preferred) {
                return (int) $preferred;
            }
        }

        $userId = $this->eligibleQuery()
            ->orderBy('endpoints.priority')
            ->orderByRaw('COALESCE(endpoints.last_call_ended_at, endpoints.created_at) ASC')
            ->value('endpoints.user_id');

        return $userId ? (int) $userId : null;
    }

    public function release(?int $endpointId, string $status = 'wrap_up'): void
    {
        if (! $endpointId) {
            return;
        }

        DB::table('telnyx_agent_endpoints')->where('id', $endpointId)->update([
            'status' => $status,
            'current_session_uuid' => null,
            'last_call_ended_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function markBusy(?int $endpointId, string $sessionUuid): void
    {
        if (! $endpointId) {
            return;
        }

        DB::table('telnyx_agent_endpoints')->where('id', $endpointId)->update([
            'status' => 'busy',
            'current_session_uuid' => $sessionUuid,
            'last_call_started_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function heartbeat(int $userId, string $requestedStatus): object
    {
        $endpoint = DB::table('telnyx_agent_endpoints')->where('user_id', $userId)->first();
        if (! $endpoint) {
            throw new RuntimeException('No Telnyx agent endpoint is configured for this user.');
        }

        $status = $requestedStatus;
        if ($endpoint->current_session_uuid && in_array($requestedStatus, ['available', 'offline'], true)) {
            $status = in_array((string) $endpoint->status, ['ringing', 'busy'], true)
                ? (string) $endpoint->status
                : 'busy';
        }

        DB::table('telnyx_agent_endpoints')->where('id', $endpoint->id)->update([
            'status' => $status,
            'last_seen_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('telnyx_agent_endpoints')->where('id', $endpoint->id)->first();
    }

    public function recordingPolicyReady(object $endpoint): bool
    {
        if (! $this->requiresRecordingPolicy()) {
            return true;
        }

        return filled($endpoint->recording_policy_acknowledged_at)
            && hash_equals(
                (string) config('telnyx.recording.notice_version'),
                (string) $endpoint->recording_policy_version,
            );
    }

    private function reserve(string $sessionUuid, ?int $userId, array $excludeEndpointIds): ?object
    {
        return DB::transaction(function () use ($sessionUuid, $userId, $excludeEndpointIds): ?object {
            $query = $this->eligibleQuery()->lockForUpdate();

            if ($userId) {
                $query->where('endpoints.user_id', $userId);
            }
            if ($excludeEndpointIds !== []) {
                $query->whereNotIn('endpoints.id', array_map('intval', $excludeEndpointIds));
            }

            $endpoint = $query
                ->orderBy('endpoints.priority')
                ->orderByRaw('COALESCE(endpoints.last_call_ended_at, endpoints.created_at) ASC')
                ->select('endpoints.*')
                ->first();

            if (! $endpoint) {
                return null;
            }

            $updated = DB::table('telnyx_agent_endpoints')
                ->where('id', $endpoint->id)
                ->where('status', 'available')
                ->whereNull('current_session_uuid')
                ->update([
                    'status' => 'ringing',
                    'current_session_uuid' => $sessionUuid,
                    'last_call_started_at' => now(),
                    'updated_at' => now(),
                ]);

            return $updated === 1
                ? DB::table('telnyx_agent_endpoints')->where('id', $endpoint->id)->first()
                : null;
        }, 3);
    }

    private function eligibleQuery(): Builder
    {
        $ttl = max(30, (int) config('telnyx.contact_center.presence_ttl_seconds', 90));
        $query = DB::table('telnyx_agent_endpoints as endpoints')
            ->join('users', 'users.id', '=', 'endpoints.user_id')
            ->where('endpoints.active', true)
            ->where('endpoints.status', 'available')
            ->whereNull('endpoints.current_session_uuid')
            ->whereNotNull('endpoints.sip_uri')
            ->where('endpoints.last_seen_at', '>=', now()->subSeconds($ttl))
            ->whereIn('users.role', ['Super Admin', 'Admin', 'Manager', 'Agent'])
            ->where('users.status', 'Active');

        if ($this->requiresRecordingPolicy()) {
            $query->whereNotNull('endpoints.recording_policy_acknowledged_at')
                ->where('endpoints.recording_policy_version', (string) config('telnyx.recording.notice_version'));
        }

        return $query;
    }

    private function requiresRecordingPolicy(): bool
    {
        return (bool) config('telnyx.recording.enabled')
            && (bool) config('telnyx.contact_center.record_all_calls');
    }
}
