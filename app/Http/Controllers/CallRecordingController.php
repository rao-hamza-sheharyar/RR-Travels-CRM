<?php

namespace App\Http\Controllers;

use App\Services\CallRecordingAuditService;
use App\Services\CallRecordingStorageService;
use App\Services\TelnyxCallRecordingService;
use App\Services\TelnyxVoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CallRecordingController extends Controller
{
    public function __construct(
        private TelnyxVoiceService $voice,
        private TelnyxCallRecordingService $recordings,
        private CallRecordingStorageService $storage,
        private CallRecordingAuditService $audit,
    ) {}

    public function setup(Request $request): JsonResponse
    {
        $this->authorizeStaff($request);

        return response()->json([
            'provider' => 'telnyx',
            'phone_number' => config('telnyx.phone_number'),
            'voice_webhook_url' => url('/webhooks/telnyx/voice'),
            'recording_webhook_url' => url('/webhooks/telnyx/recordings'),
            'status_url' => url('/api/telnyx/status'),
            'recordings_page_url' => url('/call-recordings'),
            'privacy_policy_url' => url('/privacy-policy'),
            'telnyx_enabled' => (bool) config('telnyx.enabled'),
            'voice_enabled' => (bool) config('telnyx.voice_enabled'),
            'recording_enabled' => (bool) config('telnyx.recording.enabled'),
            'recording_ready' => $this->recordings->isReady(),
            'api_key_configured' => filled(config('telnyx.api_key')),
            'public_key_configured' => filled(config('telnyx.public_key')),
            'voice_connection_configured' => filled(config('telnyx.voice_connection_id')),
            'encryption_key_configured' => filled(config('telnyx.recording.encryption_key')),
            'customer_notice_enabled' => (bool) config('telnyx.recording.customer_notice_enabled', true),
            'customer_notice_text' => config('telnyx.recording.customer_notice_text'),
            'notice_version' => config('telnyx.recording.notice_version'),
            'customer_opt_out_digit' => config('telnyx.recording.customer_opt_out_digit', '9'),
            'retention_days' => (int) config('telnyx.recording.retention_days', 90),
            'storage_disk' => config('telnyx.recording.storage_disk', 'local'),
            'delete_provider_copy_after_download' => (bool) config('telnyx.recording.delete_provider_copy_after_download', false),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->authorizeStaff($request);
        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:50'],
            'lead_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $page = max(1, (int) ($data['page'] ?? 1));
        $perPage = min(100, max(10, (int) ($data['per_page'] ?? 25)));
        $query = DB::table('telnyx_call_recordings as recordings')
            ->leftJoin('crm_leads as leads', 'leads.id', '=', 'recordings.lead_id')
            ->leftJoin('users as agents', 'agents.id', '=', 'recordings.agent_id')
            ->whereNull('recordings.deleted_at');

        if ($this->isAgentOnly($user)) {
            $query->where('recordings.agent_id', $user->id);
        }
        if (filled($data['status'] ?? null)) {
            $query->where('recordings.status', $data['status']);
        }
        if (filled($data['lead_id'] ?? null)) {
            $query->where('recordings.lead_id', (int) $data['lead_id']);
        }
        if (filled($data['search'] ?? null)) {
            $search = trim((string) $data['search']);
            $query->where(function ($nested) use ($search): void {
                $nested->where('leads.name', 'like', '%'.$search.'%')
                    ->orWhere('leads.phone', 'like', '%'.$search.'%')
                    ->orWhere('recordings.call_control_id', 'like', '%'.$search.'%')
                    ->orWhere('recordings.recording_id', 'like', '%'.$search.'%');
            });
        }

        $total = (clone $query)->count('recordings.id');
        $rows = $query
            ->orderByDesc('recordings.created_at')
            ->orderByDesc('recordings.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get([
                'recordings.id',
                'recordings.recording_id',
                'recordings.call_control_id',
                'recordings.call_session_id',
                'recordings.lead_id',
                'recordings.agent_id',
                'recordings.direction',
                'recordings.status',
                'recordings.format',
                'recordings.channels',
                'recordings.staff_notice_acknowledged',
                'recordings.staff_notice_acknowledged_at',
                'recordings.notice_version',
                'recordings.customer_notice_completed_at',
                'recordings.customer_opted_out_at',
                'recordings.recording_started_at',
                'recordings.recording_ended_at',
                'recordings.downloaded_at',
                'recordings.retention_until',
                'recordings.legal_hold',
                'recordings.legal_hold_reason',
                'recordings.mime_type',
                'recordings.size_bytes',
                'recordings.sha256',
                'recordings.processing_error',
                'recordings.last_accessed_at',
                'recordings.created_at',
                'leads.name as customer_name',
                'leads.phone as customer_phone',
                'agents.name as agent_name',
            ]);

        return response()->json([
            'recordings' => $rows,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function startRecordedCall(Request $request, int $lead): JsonResponse
    {
        $user = $this->authorizeStaff($request);
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
            'staff_notice_acknowledged' => ['required', 'accepted'],
        ]);

        $leadRow = DB::table('crm_leads')->where('id', $lead)->first();
        abort_unless($leadRow, 404, 'Lead not found.');
        if ($this->isAgentOnly($user)) {
            abort_unless((int) $leadRow->assigned_agent_id === (int) $user->id, 403, 'This lead is assigned to another agent.');
        }

        $activity = $this->voice->call(
            $leadRow,
            $user,
            $data['note'] ?? null,
            true,
            true,
        );
        $recording = DB::table('telnyx_call_recordings')
            ->where('call_control_id', $activity->provider_sid)
            ->first();

        return response()->json([
            'activity' => $activity,
            'recording' => $recording,
            'message' => 'Recorded call initiated. The customer notice and opt-out prompt will play before recording starts.',
        ], 201);
    }

    public function download(Request $request, int $id): StreamedResponse
    {
        $user = $this->authorizeStaff($request);
        $recording = $this->findRecording($id);
        $this->authorizeRecordingAccess($user, $recording);

        if ($recording->status === 'privacy_review_required' && ! $this->isAdmin($user)) {
            abort(403, 'Admin privacy review is required before this recording can be accessed.');
        }
        if (! $recording->downloaded_at || ! $recording->storage_path) {
            abort(409, 'The encrypted recording is not available for download yet.');
        }

        DB::table('telnyx_call_recordings')->where('id', $recording->id)->update([
            'last_accessed_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->record('recording_downloaded', (int) $recording->id, (int) $user->id, [
            'sha256' => $recording->sha256,
        ], $request);

        return response()->streamDownload(
            fn () => $this->storage->streamDecrypted($recording),
            $this->storage->downloadFilename($recording),
            [
                'Content-Type' => (string) ($recording->mime_type ?: 'application/octet-stream'),
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function stop(Request $request, int $id): JsonResponse
    {
        $user = $this->authorizeStaff($request);
        $recording = $this->findRecording($id);
        $this->authorizeRecordingAccess($user, $recording);
        $this->recordings->stopRecording($recording, (int) $user->id);

        return response()->json(['stopped' => true]);
    }

    public function legalHold(Request $request, int $id): JsonResponse
    {
        $user = $this->authorizeAdmin($request);
        $recording = $this->findRecording($id);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:2000', 'required_if:enabled,true'],
        ]);

        $enabled = (bool) $data['enabled'];
        DB::table('telnyx_call_recordings')->where('id', $recording->id)->update([
            'legal_hold' => $enabled,
            'legal_hold_reason' => $enabled ? trim((string) $data['reason']) : null,
            'legal_hold_by' => $enabled ? $user->id : null,
            'legal_hold_at' => $enabled ? now() : null,
            'updated_at' => now(),
        ]);
        $this->audit->record($enabled ? 'legal_hold_enabled' : 'legal_hold_released', (int) $recording->id, (int) $user->id, [
            'reason' => $data['reason'] ?? null,
        ], $request);

        return response()->json(['legal_hold' => $enabled]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $this->authorizeAdmin($request);
        $recording = $this->findRecording($id);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'delete_provider_copy' => ['nullable', 'boolean'],
        ]);

        if ($recording->legal_hold) {
            abort(409, 'This recording is under legal hold and cannot be deleted.');
        }

        $deleteProviderCopy = (bool) ($data['delete_provider_copy'] ?? true);
        $providerDeletedAt = $recording->provider_deleted_at;

        try {
            if ($deleteProviderCopy && $recording->recording_id && ! $providerDeletedAt) {
                $this->storage->deleteProviderCopy((string) $recording->recording_id);
                $providerDeletedAt = now();
            }
            $this->storage->deleteLocalCopy($recording);
        } catch (RuntimeException $exception) {
            return response()->json(['deleted' => false, 'message' => $exception->getMessage()], 502);
        }

        DB::table('telnyx_call_recordings')->where('id', $recording->id)->update([
            'status' => 'deleted',
            'provider_deleted_at' => $providerDeletedAt,
            'deleted_by' => $user->id,
            'deletion_reason' => trim((string) $data['reason']),
            'deleted_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->record('recording_deleted', (int) $recording->id, (int) $user->id, [
            'reason' => $data['reason'],
            'provider_copy_requested' => $deleteProviderCopy,
            'provider_copy_deleted' => filled($providerDeletedAt),
        ], $request);

        return response()->json(['deleted' => true]);
    }

    private function findRecording(int $id): object
    {
        $recording = DB::table('telnyx_call_recordings')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first();
        abort_unless($recording, 404, 'Call recording not found.');

        return $recording;
    }

    private function authorizeRecordingAccess(object $user, object $recording): void
    {
        if ($this->isAgentOnly($user)) {
            abort_unless((int) $recording->agent_id === (int) $user->id, 403, 'Recording access denied.');
        }
    }

    private function authorizeStaff(Request $request): object
    {
        $user = $request->user();
        abort_unless($user, 401);
        $role = $this->role($user);
        abort_unless(in_array($role, ['super_admin', 'admin', 'manager', 'agent'], true), 403, 'Call recording access denied.');

        return $user;
    }

    private function authorizeAdmin(Request $request): object
    {
        $user = $request->user();
        abort_unless($user, 401);
        abort_unless($this->isAdmin($user), 403, 'Admin access is required.');

        return $user;
    }

    private function isAdmin(object $user): bool
    {
        return in_array($this->role($user), ['super_admin', 'admin'], true);
    }

    private function isAgentOnly(object $user): bool
    {
        return $this->role($user) === 'agent';
    }

    private function role(object $user): string
    {
        return strtolower(str_replace(['-', ' '], '_', trim((string) ($user->role ?? ''))));
    }
}
