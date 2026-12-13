<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class CallRecordingAuditService
{
    public function record(
        string $action,
        ?int $recordingRowId = null,
        ?int $actorId = null,
        array $context = [],
        ?Request $request = null,
    ): void {
        try {
            DB::table('telnyx_call_recording_audits')->insert([
                'recording_row_id' => $recordingRowId,
                'actor_id' => $actorId,
                'action' => $action,
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 500) : null,
                'context' => $context === []
                    ? null
                    : json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable) {
            // Recording delivery and privacy actions must not fail solely because audit storage is unavailable.
        }
    }
}
