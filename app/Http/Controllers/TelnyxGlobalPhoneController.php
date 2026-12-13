<?php

namespace App\Http\Controllers;

use App\Services\TelnyxAdvancedContactCenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class TelnyxGlobalPhoneController extends Controller
{
    public function __construct(private TelnyxAdvancedContactCenterService $contactCenter) {}

    public function status(Request $request): JsonResponse
    {
        $user = $this->staff($request);
        $endpoint = DB::table('telnyx_agent_endpoints')->where('user_id', $user->id)->first();
        $session = $endpoint?->current_session_uuid
            ? DB::table('telnyx_call_sessions')->where('session_uuid', $endpoint->current_session_uuid)->first()
            : null;

        return response()->json([
            'provider' => 'telnyx',
            'enabled' => (bool) config('telnyx.enabled')
                && (bool) config('telnyx.voice_enabled')
                && (bool) config('telnyx.contact_center.enabled'),
            'parallel_ring_enabled' => (bool) config('telnyx.contact_center.parallel_ring_enabled'),
            'global_phone_enabled' => (bool) config('telnyx.contact_center.global_phone_enabled'),
            'heartbeat_seconds' => max(15, (int) config('telnyx.contact_center.heartbeat_seconds', 25)),
            'presence_ttl_seconds' => max(30, (int) config('telnyx.contact_center.presence_ttl_seconds', 90)),
            'endpoint' => $endpoint,
            'current_session' => $session,
            'current_call_context' => $session ? $this->context($session) : null,
            'transfer_targets' => $this->contactCenter->transferTargets((int) $user->id),
        ]);
    }

    public function transferTargets(Request $request): JsonResponse
    {
        $user = $this->staff($request);
        return response()->json(['targets' => $this->contactCenter->transferTargets((int) $user->id)]);
    }

    public function transfer(Request $request): JsonResponse
    {
        $user = $this->staff($request);
        $data = $request->validate([
            'session_uuid' => ['required', 'uuid'],
            'target_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        try {
            $transfer = $this->contactCenter->startAssistedTransfer(
                (string) $data['session_uuid'],
                (int) $user->id,
                (int) $data['target_user_id'],
                $request->ip(),
            );
        } catch (RuntimeException $e) {
            return response()->json(['transferred' => false, 'message' => $e->getMessage()], 409);
        }

        return response()->json(['transferred' => true, 'transfer' => $transfer], 202);
    }

    public function transfers(Request $request): JsonResponse
    {
        $user = $this->staff($request);
        $limit = min(100, max(10, (int) $request->query('limit', 30)));
        $query = DB::table('telnyx_call_transfers as transfers')
            ->join('users as sources', 'sources.id', '=', 'transfers.from_agent_id')
            ->join('users as targets', 'targets.id', '=', 'transfers.to_agent_id')
            ->leftJoin('telnyx_call_sessions as sessions', 'sessions.session_uuid', '=', 'transfers.session_uuid');

        if (! $this->manager($user)) {
            $query->where(fn ($q) => $q->where('transfers.from_agent_id', $user->id)->orWhere('transfers.to_agent_id', $user->id));
        }

        return response()->json([
            'transfers' => $query->orderByDesc('transfers.created_at')->limit($limit)->get([
                'transfers.*',
                'sources.name as from_agent_name',
                'targets.name as to_agent_name',
                'sessions.customer_phone',
            ]),
        ]);
    }

    private function context(object $session): array
    {
        $lead = $session->lead_id ? DB::table('crm_leads')->where('id', $session->lead_id)->first() : null;
        $owner = $lead?->assigned_agent_id ? DB::table('users')->where('id', $lead->assigned_agent_id)->first() : null;
        $connected = $session->agent_id ? DB::table('users')->where('id', $session->agent_id)->first() : null;
        $latestTransfer = DB::table('telnyx_call_transfers as transfers')
            ->join('users as targets', 'targets.id', '=', 'transfers.to_agent_id')
            ->where('transfers.session_uuid', $session->session_uuid)
            ->orderByDesc('transfers.id')
            ->first(['transfers.*', 'targets.name as target_agent_name']);

        return [
            'session_uuid' => (string) $session->session_uuid,
            'direction' => (string) $session->direction,
            'status' => (string) $session->status,
            'customer_phone' => $session->customer_phone,
            'customer' => $lead ? [
                'id' => (int) $lead->id,
                'name' => $lead->name ?? null,
                'stage' => $lead->stage ?? null,
                'destination' => $lead->destination ?? null,
            ] : null,
            'owner' => $owner ? ['id' => (int) $owner->id, 'name' => $owner->name, 'role' => $owner->role] : null,
            'connected_agent' => $connected ? ['id' => (int) $connected->id, 'name' => $connected->name] : null,
            'transfer' => $latestTransfer,
            'started_at' => $session->created_at,
            'bridged_at' => $session->bridged_at,
        ];
    }

    private function staff(Request $request): object
    {
        $user = $request->user();
        abort_unless($user, 401);
        abort_unless(in_array((string) $user->role, ['Super Admin', 'Admin', 'Manager', 'Agent'], true), 403, 'Agent phone access denied.');
        return $user;
    }

    private function manager(object $user): bool
    {
        return in_array((string) $user->role, ['Super Admin', 'Admin', 'Manager'], true);
    }
}
