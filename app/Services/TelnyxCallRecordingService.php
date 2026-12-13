<?php

namespace App\Services;

use App\Jobs\DownloadTelnyxCallRecording;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class TelnyxCallRecordingService
{
    public function __construct(private CallRecordingAuditService $audit) {}

    public function isReady(): bool
    {
        return (bool) config('telnyx.enabled')
            && (bool) config('telnyx.voice_enabled')
            && (bool) config('telnyx.recording.enabled')
            && filled(config('telnyx.api_key'))
            && filled(config('telnyx.voice_connection_id'))
            && $this->hasValidEncryptionKey();
    }

    public function registerRequestedCall(
        array $call,
        object $lead,
        object $agent,
        ?object $activity,
        bool $staffAcknowledged,
    ): object {
        if (! $staffAcknowledged) {
            throw new RuntimeException('Staff recording notice acknowledgement is required.');
        }

        $callControlId = trim((string) ($call['call_control_id'] ?? ''));
        if ($callControlId === '') {
            throw new RuntimeException('Cannot register a recorded call without a call control ID.');
        }

        $noticeText = (string) config('telnyx.recording.customer_notice_text');
        $now = now();
        $values = [
            'call_control_id' => $callControlId,
            'call_leg_id' => $call['call_leg_id'] ?? null,
            'call_session_id' => $call['call_session_id'] ?? null,
            'activity_id' => $activity?->id,
            'lead_id' => $lead->id ?? null,
            'agent_id' => $agent->id ?? null,
            'customer_id' => $lead->customer_id ?? null,
            'booking_id' => $lead->booking_id ?? null,
            'direction' => 'outbound',
            'status' => 'requested',
            'format' => (string) config('telnyx.recording.format', 'mp3'),
            'channels' => (string) config('telnyx.recording.channels', 'dual'),
            'recording_track' => (string) config('telnyx.recording.track', 'both'),
            'staff_notice_acknowledged' => true,
            'staff_notice_acknowledged_by' => $agent->id ?? null,
            'staff_notice_acknowledged_at' => $now,
            'notice_version' => (string) config('telnyx.recording.notice_version'),
            'notice_text_sha256' => hash('sha256', $noticeText),
            'customer_opt_out_digit' => (string) config('telnyx.recording.customer_opt_out_digit', '9'),
            'retention_until' => $now->copy()->addDays(max(1, (int) config('telnyx.recording.retention_days', 90))),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('telnyx_call_recordings')->updateOrInsert(
            ['call_control_id' => $callControlId],
            $values,
        );

        $row = DB::table('telnyx_call_recordings')->where('call_control_id', $callControlId)->first();
        $this->audit->record('staff_notice_acknowledged', (int) $row->id, (int) ($agent->id ?? 0), [
            'notice_version' => $row->notice_version,
            'notice_text_sha256' => $row->notice_text_sha256,
            'lead_id' => $row->lead_id,
        ]);

        return $row;
    }

    public function handleVoiceEvent(
        string $eventType,
        array $data,
        array $payload,
        ?object $lead,
        ?object $activity,
    ): void {
        if (! (bool) config('telnyx.recording.enabled')) {
            return;
        }

        $callControlId = trim((string) ($payload['call_control_id'] ?? ''));
        if ($callControlId === '') {
            return;
        }

        $row = DB::table('telnyx_call_recordings')->where('call_control_id', $callControlId)->first();

        if ($eventType === 'call.recording.saved') {
            $row = $this->registerSavedRecording($row, $data, $payload, $lead, $activity);
            if (! $row->downloaded_at && ! $row->customer_opted_out_at) {
                DownloadTelnyxCallRecording::dispatch((int) $row->id);
            }
            return;
        }

        if ($eventType === 'call.recording.error') {
            if ($row) {
                DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
                    'status' => 'recording_failed',
                    'processing_error' => mb_substr((string) ($payload['error'] ?? $payload['failure_reason'] ?? 'Telnyx recording error.'), 0, 5000),
                    'updated_at' => now(),
                ]);
                $this->audit->record('recording_failed', (int) $row->id, null, ['event_id' => $data['id'] ?? null]);
            }
            return;
        }

        if (! $row || $row->customer_opted_out_at || $row->deleted_at) {
            return;
        }

        match ($eventType) {
            'call.answered' => $this->requestCustomerNotice($row, (string) ($payload['client_state'] ?? '')),
            'call.gather.ended' => $this->completeCustomerNotice($row, $payload),
            'call.hangup' => $this->markCallEnded($row, $payload, $data),
            default => null,
        };
    }

    public function stopRecording(object $recording, int $actorId): void
    {
        if (! in_array((string) $recording->status, ['recording', 'recording_starting'], true)) {
            throw new RuntimeException('This call is not currently recording.');
        }

        $this->command(
            (string) $recording->call_control_id,
            'record_stop',
            ['command_id' => $this->commandId((int) $recording->id, 'record-stop')],
        );

        DB::table('telnyx_call_recordings')->where('id', $recording->id)->update([
            'status' => 'recording_stopping',
            'updated_at' => now(),
        ]);
        $this->audit->record('recording_stop_requested', (int) $recording->id, $actorId);
    }

    private function requestCustomerNotice(object $row, string $clientState): void
    {
        if (! (bool) config('telnyx.recording.customer_notice_enabled', true)) {
            $this->startRecording($row, $clientState);
            return;
        }

        $claimed = DB::table('telnyx_call_recordings')
            ->where('id', $row->id)
            ->whereNull('customer_notice_requested_at')
            ->whereNull('customer_opted_out_at')
            ->update([
                'status' => 'notice_playing',
                'customer_notice_requested_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return;
        }

        $digit = (string) config('telnyx.recording.customer_opt_out_digit', '9');
        $payload = [
            'payload' => (string) config('telnyx.recording.customer_notice_text'),
            'voice' => (string) config('telnyx.recording.voice', 'female'),
            'language' => (string) config('telnyx.recording.language', 'en-GB'),
            'minimum_digits' => 1,
            'maximum_digits' => 1,
            'valid_digits' => $digit,
            'maximum_tries' => 1,
            'timeout_millis' => max(1000, (int) config('telnyx.recording.notice_timeout_millis', 5000)),
            'client_state' => $clientState !== '' ? $clientState : $this->recordingClientState($row),
            'command_id' => $this->commandId((int) $row->id, 'customer-notice'),
        ];

        try {
            $this->command((string) $row->call_control_id, 'gather_using_speak', $payload);
            $this->audit->record('customer_notice_requested', (int) $row->id, null, [
                'notice_version' => $row->notice_version,
                'opt_out_digit' => $digit,
            ]);
        } catch (Throwable $exception) {
            DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
                'status' => 'notice_failed',
                'processing_error' => mb_substr($exception->getMessage(), 0, 5000),
                'updated_at' => now(),
            ]);
            throw $exception;
        }
    }

    private function completeCustomerNotice(object $row, array $payload): void
    {
        $digits = trim((string) ($payload['digits'] ?? ''));
        $optOutDigit = (string) ($row->customer_opt_out_digit ?: config('telnyx.recording.customer_opt_out_digit', '9'));

        if ($digits === $optOutDigit) {
            DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
                'status' => 'customer_opted_out',
                'customer_notice_completed_at' => now(),
                'customer_opted_out_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record('customer_opted_out', (int) $row->id, null, ['digit' => $digits]);
            return;
        }

        DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
            'customer_notice_completed_at' => now(),
            'updated_at' => now(),
        ]);

        $fresh = DB::table('telnyx_call_recordings')->where('id', $row->id)->first();
        $this->startRecording($fresh, (string) ($payload['client_state'] ?? ''));
    }

    private function startRecording(object $row, string $clientState): void
    {
        $claimed = DB::table('telnyx_call_recordings')
            ->where('id', $row->id)
            ->whereNotIn('status', ['recording', 'recording_starting', 'stored', 'customer_opted_out'])
            ->whereNull('customer_opted_out_at')
            ->update([
                'status' => 'recording_starting',
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return;
        }

        $payload = [
            'format' => (string) config('telnyx.recording.format', 'mp3'),
            'channels' => (string) config('telnyx.recording.channels', 'dual'),
            'recording_track' => (string) config('telnyx.recording.track', 'both'),
            'play_beep' => (bool) config('telnyx.recording.play_beep', true),
            'max_length' => max(1, min(14400, (int) config('telnyx.recording.max_length_seconds', 14400))),
            'client_state' => $clientState !== '' ? $clientState : $this->recordingClientState($row),
            'command_id' => $this->commandId((int) $row->id, 'record-start'),
        ];

        try {
            $this->command((string) $row->call_control_id, 'record_start', $payload);
            DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
                'status' => 'recording',
                'recording_started_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record('recording_started', (int) $row->id);
        } catch (Throwable $exception) {
            DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
                'status' => 'recording_failed',
                'processing_error' => mb_substr($exception->getMessage(), 0, 5000),
                'updated_at' => now(),
            ]);
            throw $exception;
        }
    }

    private function registerSavedRecording(
        ?object $row,
        array $data,
        array $payload,
        ?object $lead,
        ?object $activity,
    ): object {
        $recordingId = trim((string) ($payload['recording_id'] ?? ''));
        $callControlId = trim((string) ($payload['call_control_id'] ?? ''));
        if ($recordingId === '' || $callControlId === '') {
            throw new RuntimeException('Telnyx recording.saved webhook is missing required identifiers.');
        }

        $now = now();
        if (! $row) {
            DB::table('telnyx_call_recordings')->insertOrIgnore([
                'recording_id' => $recordingId,
                'call_control_id' => $callControlId,
                'call_leg_id' => $payload['call_leg_id'] ?? null,
                'call_session_id' => $payload['call_session_id'] ?? null,
                'activity_id' => $activity?->id,
                'lead_id' => $lead?->id,
                'agent_id' => $lead?->assigned_agent_id,
                'customer_id' => $lead?->customer_id,
                'booking_id' => $lead?->booking_id,
                'direction' => $this->direction((string) ($payload['direction'] ?? '')),
                'status' => 'privacy_review_required',
                'format' => $payload['format'] ?? null,
                'channels' => $payload['channels'] ?? null,
                'recording_track' => $payload['recording_track'] ?? null,
                'staff_notice_acknowledged' => false,
                'notice_version' => (string) config('telnyx.recording.notice_version'),
                'notice_text_sha256' => hash('sha256', (string) config('telnyx.recording.customer_notice_text')),
                'recording_started_at' => $this->parseTimestamp($payload['recording_started_at'] ?? null),
                'recording_ended_at' => $this->parseTimestamp($payload['recording_ended_at'] ?? null),
                'retention_until' => $now->copy()->addDays(max(1, (int) config('telnyx.recording.retention_days', 90))),
                'processing_error' => 'Recording received without a matching staff acknowledgement and notice workflow. Admin privacy review required.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $row = DB::table('telnyx_call_recordings')->where('call_control_id', $callControlId)->first();
            $this->audit->record('privacy_review_required', (int) $row->id, null, ['event_id' => $data['id'] ?? null]);
        }

        $status = $row->staff_notice_acknowledged ? 'recording_saved' : 'privacy_review_required';
        DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
            'recording_id' => $recordingId,
            'call_leg_id' => $payload['call_leg_id'] ?? $row->call_leg_id,
            'call_session_id' => $payload['call_session_id'] ?? $row->call_session_id,
            'activity_id' => $activity?->id ?? $row->activity_id,
            'lead_id' => $lead?->id ?? $row->lead_id,
            'format' => $payload['format'] ?? $row->format,
            'channels' => $payload['channels'] ?? $row->channels,
            'status' => $status,
            'recording_started_at' => $this->parseTimestamp($payload['recording_started_at'] ?? null) ?: $row->recording_started_at,
            'recording_ended_at' => $this->parseTimestamp($payload['recording_ended_at'] ?? null) ?: now(),
            'updated_at' => now(),
        ]);

        return DB::table('telnyx_call_recordings')->where('id', $row->id)->first();
    }

    private function markCallEnded(object $row, array $payload, array $data): void
    {
        if (in_array((string) $row->status, ['stored', 'customer_opted_out', 'privacy_review_required'], true)) {
            return;
        }

        DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
            'status' => $row->recording_started_at ? 'awaiting_recording' : 'call_ended_without_recording',
            'recording_ended_at' => $row->recording_ended_at ?: $this->parseTimestamp($data['occurred_at'] ?? null),
            'processing_error' => $row->recording_started_at
                ? null
                : 'Call ended before the customer notice and recording workflow completed.',
            'updated_at' => now(),
        ]);
    }

    private function command(string $callControlId, string $action, array $payload): array
    {
        $response = Http::acceptJson()
            ->asJson()
            ->withToken((string) config('telnyx.api_key'))
            ->timeout((int) config('telnyx.request_timeout', 10))
            ->post(
                'https://api.telnyx.com/v2/calls/'.rawurlencode($callControlId).'/actions/'.$action,
                $payload,
            );

        if (! $response->successful()) {
            $message = (string) data_get($response->json(), 'errors.0.detail', 'Telnyx call recording command failed.');
            throw new RuntimeException($message);
        }

        return (array) ($response->json('data') ?? []);
    }

    private function recordingClientState(object $row): string
    {
        return base64_encode(json_encode([
            'recording_row_id' => (int) $row->id,
            'lead_id' => $row->lead_id,
            'agent_id' => $row->agent_id,
            'recording_requested' => true,
            'notice_version' => $row->notice_version,
        ], JSON_UNESCAPED_SLASHES));
    }

    private function commandId(int $rowId, string $action): string
    {
        return substr(hash('sha256', 'rr-travels:'.$rowId.':'.$action), 0, 36);
    }

    private function parseTimestamp(mixed $value): ?Carbon
    {
        try {
            return filled($value) ? Carbon::parse((string) $value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function direction(string $direction): string
    {
        return in_array(strtolower($direction), ['incoming', 'inbound'], true) ? 'inbound' : 'outbound';
    }

    private function hasValidEncryptionKey(): bool
    {
        $configured = trim((string) config('telnyx.recording.encryption_key'));
        if (str_starts_with($configured, 'base64:')) {
            $configured = substr($configured, 7);
        }
        $decoded = base64_decode($configured, true);

        return is_string($decoded)
            && strlen($decoded) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;
    }
}
