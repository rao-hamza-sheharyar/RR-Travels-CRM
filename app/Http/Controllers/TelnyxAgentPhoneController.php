<?php

namespace App\Http\Controllers;

use App\Services\TelnyxAgentSelector;
use App\Services\TelnyxCallControlClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class TelnyxAgentPhoneController extends Controller
{
    public function __construct(
        private TelnyxCallControlClient $client,
        private TelnyxAgentSelector $agents,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $user = $this->authorizeStaff($request);
        $endpoint = DB::table('telnyx_agent_endpoints')->where('user_id', $user->id)->first();
        $session = $endpoint?->current_session_uuid
            ? DB::table('telnyx_call_sessions')->where('session_uuid', $endpoint->current_session_uuid)->first()
            : null;

        return response()->json([
            'provider' => 'telnyx',
            'contact_center_enabled' => (bool) config('telnyx.contact_center.enabled'),
            'record_all_calls' => (bool) config('telnyx.contact_center.record_all_calls'),
            'recording_ready' => (bool) config('telnyx.recording.enabled')
                && filled(config('telnyx.recording.encryption_key')),
            'recording_policy_version' => (string) config('telnyx.recording.notice_version'),
            'recording_policy_acknowledged' => $endpoint
                && filled($endpoint->recording_policy_acknowledged_at)
                && hash_equals(
                    (string) config('telnyx.recording.notice_version'),
                    (string) $endpoint->recording_policy_version,
                ),
            'endpoint' => $endpoint,
            'current_session' => $session,
            'heartbeat_seconds' => max(15, (int) config('telnyx.contact_center.heartbeat_seconds', 25)),
            'voice_webhook_url' => url('/webhooks/telnyx/voice'),
            'phone_page_url' => url('/agent-phone'),
            'outbound_caller_number' => (string) config('telnyx.phone_number'),
        ]);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $user = $this->authorizeStaff($request);
        $data = $request->validate([
            'status' => ['required', 'in:available,offline,wrap_up'],
        ]);

        try {
            $endpoint = $this->agents->heartbeat((int) $user->id, (string) $data['status']);
        } catch (RuntimeException $exception) {
            return response()->json(['updated' => false, 'message' => $exception->getMessage()], 409);
        }

        return response()->json(['updated' => true, 'endpoint' => $endpoint]);
    }

    public function acknowledgeRecordingPolicy(Request $request): JsonResponse
    {
        $user = $this->authorizeStaff($request);
        $request->validate(['accepted' => ['required', 'accepted']]);

        $updated = DB::table('telnyx_agent_endpoints')->where('user_id', $user->id)->update([
            'recording_policy_version' => (string) config('telnyx.recording.notice_version'),
            'recording_policy_acknowledged_at' => now(),
            'updated_at' => now(),
        ]);
        if ($updated !== 1) {
            return response()->json(['acknowledged' => false, 'message' => 'No Telnyx agent endpoint is configured.'], 409);
        }

        return response()->json([
            'acknowledged' => true,
            'version' => (string) config('telnyx.recording.notice_version'),
        ]);
    }

    public function token(Request $request): JsonResponse
    {
        $user = $this->authorizeStaff($request);
        $endpoint = DB::table('telnyx_agent_endpoints')
            ->where('user_id', $user->id)
            ->where('active', true)
            ->first();

        abort_unless($endpoint, 409, 'No active Telnyx agent endpoint is configured.');
        abort_unless($endpoint->endpoint_type === 'webrtc', 409, 'This agent uses a SIP endpoint, not the browser WebRTC phone.');
        abort_unless(filled($endpoint->telephony_credential_id), 409, 'The WebRTC telephony credential is not provisioned.');

        try {
            $token = $this->client->createTelephonyToken((string) $endpoint->telephony_credential_id);
        } catch (RuntimeException $exception) {
            return response()->json(['issued' => false, 'message' => $exception->getMessage()], 502);
        }

        return response()->json([
            'issued' => true,
            'token' => $token,
            'expires_in_seconds' => 86400,
            'sip_uri' => $endpoint->sip_uri,
        ]);
    }

    public function endpoints(Request $request): JsonResponse
    {
        $this->authorizeManager($request);

        $rows = DB::table('telnyx_agent_endpoints as endpoints')
            ->join('users', 'users.id', '=', 'endpoints.user_id')
            ->orderBy('users.name')
            ->get([
                'endpoints.*',
                'users.name as user_name',
                'users.email as user_email',
                'users.role as user_role',
            ]);

        return response()->json(['endpoints' => $rows]);
    }

    public function upsertEndpoint(Request $request, int $user): JsonResponse
    {
        $this->authorizeManager($request);
        $target = DB::table('users')->where('id', $user)->first();
        abort_unless($target, 404, 'Staff user not found.');
        abort_unless(in_array((string) $target->role, ['Super Admin', 'Admin', 'Manager', 'Agent'], true), 422, 'This user role cannot receive calls.');

        $data = $request->validate([
            'endpoint_type' => ['required', 'in:sip,webrtc'],
            'sip_uri' => ['nullable', 'string', 'max:255', 'required_if:endpoint_type,sip', 'regex:/^sips?:[^\s]+$/i'],
            'display_name' => ['nullable', 'string', 'max:150'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'active' => ['nullable', 'boolean'],
        ]);

        $now = now();
        $values = [
            'endpoint_type' => $data['endpoint_type'],
            'sip_uri' => $data['endpoint_type'] === 'sip' ? trim((string) $data['sip_uri']) : null,
            'display_name' => trim((string) ($data['display_name'] ?? $target->name)),
            'priority' => (int) ($data['priority'] ?? 100),
            'active' => (bool) ($data['active'] ?? true),
            'status' => 'offline',
            'current_session_uuid' => null,
            'updated_at' => $now,
        ];

        $existing = DB::table('telnyx_agent_endpoints')->where('user_id', $user)->first();
        if ($existing) {
            if ($data['endpoint_type'] === 'sip') {
                $values['telephony_credential_id'] = null;
                $values['sip_username'] = null;
            }
            DB::table('telnyx_agent_endpoints')->where('id', $existing->id)->update($values);
        } else {
            DB::table('telnyx_agent_endpoints')->insert($values + [
                'user_id' => $user,
                'created_at' => $now,
            ]);
        }

        return response()->json([
            'endpoint' => DB::table('telnyx_agent_endpoints')->where('user_id', $user)->first(),
        ]);
    }

    public function provisionWebrtc(Request $request, int $user): JsonResponse
    {
        $this->authorizeManager($request);
        $target = DB::table('users')->where('id', $user)->first();
        abort_unless($target, 404, 'Staff user not found.');
        abort_unless(in_array((string) $target->role, ['Super Admin', 'Admin', 'Manager', 'Agent'], true), 422, 'This user role cannot receive calls.');

        $connectionId = trim((string) config('telnyx.contact_center.webrtc_connection_id'));
        if ($connectionId === '') {
            return response()->json([
                'provisioned' => false,
                'message' => 'TELNYX_WEBRTC_CONNECTION_ID is not configured.',
            ], 409);
        }

        $existing = DB::table('telnyx_agent_endpoints')->where('user_id', $user)->first();
        try {
            $credential = $this->client->createTelephonyCredential($connectionId, [
                'name' => 'RR CRM '.$target->name.' #'.$target->id,
                'tag' => 'rr-travels-crm',
                'expires_at' => now()->addYear()->toIso8601String(),
            ]);
            $credentialId = trim((string) ($credential['id'] ?? ''));
            $sipUsername = trim((string) ($credential['sip_username'] ?? ''));
            if ($credentialId === '' || $sipUsername === '') {
                throw new RuntimeException('Telnyx did not return the WebRTC credential identifiers.');
            }

            $now = now();
            DB::table('telnyx_agent_endpoints')->updateOrInsert(
                ['user_id' => $user],
                [
                    'endpoint_type' => 'webrtc',
                    'sip_uri' => 'sip:'.$sipUsername.'@sip.telnyx.com',
                    'telephony_credential_id' => $credentialId,
                    'sip_username' => $sipUsername,
                    'display_name' => $target->name,
                    'priority' => $existing?->priority ?? 100,
                    'active' => true,
                    'status' => 'offline',
                    'current_session_uuid' => null,
                    'metadata' => json_encode(['credential_expires_at' => $credential['expires_at'] ?? null]),
                    'created_at' => $existing?->created_at ?? $now,
                    'updated_at' => $now,
                ],
            );

            if ($existing?->telephony_credential_id
                && $existing->telephony_credential_id !== $credentialId) {
                try {
                    $this->client->deleteTelephonyCredential((string) $existing->telephony_credential_id);
                } catch (Throwable) {
                    // The new credential is active; stale credential cleanup can be retried manually.
                }
            }
        } catch (RuntimeException $exception) {
            return response()->json(['provisioned' => false, 'message' => $exception->getMessage()], 502);
        }

        return response()->json([
            'provisioned' => true,
            'endpoint' => DB::table('telnyx_agent_endpoints')->where('user_id', $user)->first(),
        ], 201);
    }

    public function sessions(Request $request): JsonResponse
    {
        $user = $this->authorizeStaff($request);
        $limit = min(200, max(20, (int) $request->query('limit', 50)));
        $query = DB::table('telnyx_call_sessions as sessions')
            ->leftJoin('users as agents', 'agents.id', '=', 'sessions.agent_id')
            ->leftJoin('crm_leads as leads', 'leads.id', '=', 'sessions.lead_id');

        if (! $this->isManager($user)) {
            $query->where('sessions.agent_id', $user->id);
        }

        return response()->json([
            'sessions' => $query
                ->orderByDesc('sessions.created_at')
                ->limit($limit)
                ->get([
                    'sessions.*',
                    'agents.name as agent_name',
                    'leads.name as customer_name',
                ]),
        ]);
    }

    private function authorizeStaff(Request $request): object
    {
        $user = $request->user();
        abort_unless($user, 401);
        abort_unless(in_array((string) $user->role, ['Super Admin', 'Admin', 'Manager', 'Agent'], true), 403, 'Agent phone access denied.');

        return $user;
    }

    private function authorizeManager(Request $request): object
    {
        $user = $this->authorizeStaff($request);
        abort_unless($this->isManager($user), 403, 'Agent endpoint administration requires Manager or Admin access.');

        return $user;
    }

    private function isManager(object $user): bool
    {
        return in_array((string) $user->role, ['Super Admin', 'Admin', 'Manager'], true);
    }
}
