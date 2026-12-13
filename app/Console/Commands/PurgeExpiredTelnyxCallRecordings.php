<?php

namespace App\Console\Commands;

use App\Services\CallRecordingAuditService;
use App\Services\CallRecordingStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class PurgeExpiredTelnyxCallRecordings extends Command
{
    protected $signature = 'telnyx:purge-call-recordings {--limit=500} {--dry-run}';
    protected $description = 'Securely purge expired Telnyx call recordings that are not under legal hold';

    public function handle(
        CallRecordingStorageService $storage,
        CallRecordingAuditService $audit,
    ): int {
        $limit = max(1, min(5000, (int) $this->option('limit')));
        $dryRun = (bool) $this->option('dry-run');
        $rows = DB::table('telnyx_call_recordings')
            ->whereNull('deleted_at')
            ->where('legal_hold', false)
            ->whereNotNull('retention_until')
            ->where('retention_until', '<=', now())
            ->whereNotIn('status', ['recording', 'recording_starting', 'recording_stopping'])
            ->orderBy('retention_until')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No expired call recordings are eligible for purge.');
            return self::SUCCESS;
        }

        $deleted = 0;
        $failed = 0;
        foreach ($rows as $row) {
            if ($dryRun) {
                $this->line("Would purge recording row {$row->id} ({$row->recording_id})");
                continue;
            }

            try {
                if ($row->recording_id && ! $row->provider_deleted_at) {
                    $storage->deleteProviderCopy((string) $row->recording_id);
                }
                $storage->deleteLocalCopy($row);

                DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
                    'status' => 'retention_purged',
                    'provider_deleted_at' => $row->provider_deleted_at ?: now(),
                    'deletion_reason' => 'Automatic retention expiry',
                    'deleted_at' => now(),
                    'updated_at' => now(),
                ]);
                $audit->record('retention_purged', (int) $row->id, null, [
                    'retention_until' => $row->retention_until,
                ]);
                $deleted++;
            } catch (Throwable $exception) {
                DB::table('telnyx_call_recordings')->where('id', $row->id)->update([
                    'processing_error' => mb_substr('Retention purge failed: '.$exception->getMessage(), 0, 5000),
                    'updated_at' => now(),
                ]);
                $this->error("Recording row {$row->id}: {$exception->getMessage()}");
                $failed++;
            }
        }

        $this->info($dryRun
            ? "Dry run complete for {$rows->count()} recording(s)."
            : "Purged {$deleted} recording(s); {$failed} failed."
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
