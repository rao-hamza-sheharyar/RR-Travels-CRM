<?php

namespace App\Jobs;

use App\Services\CallRecordingAuditService;
use App\Services\CallRecordingStorageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class DownloadTelnyxCallRecording implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 300;

    public function __construct(public int $recordingRowId) {}

    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(
        CallRecordingStorageService $storage,
        CallRecordingAuditService $audit,
    ): void {
        $recording = DB::table('telnyx_call_recordings')
            ->where('id', $this->recordingRowId)
            ->whereNull('deleted_at')
            ->first();

        if (! $recording || $recording->downloaded_at || $recording->customer_opted_out_at) {
            return;
        }

        $stored = $storage->store($recording);
        $audit->record('recording_stored', (int) $recording->id, null, [
            'recording_id' => $recording->recording_id,
            'size_bytes' => $stored->size_bytes ?? null,
            'sha256' => $stored->sha256 ?? null,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        DB::table('telnyx_call_recordings')->where('id', $this->recordingRowId)->update([
            'status' => 'storage_failed',
            'processing_error' => mb_substr($exception?->getMessage() ?: 'Recording download job failed.', 0, 5000),
            'updated_at' => now(),
        ]);
    }
}
