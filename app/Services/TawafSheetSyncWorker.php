<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class TawafSheetSyncWorker
{
    public function run(
        callable $sync,
        string $lockPath,
        int $limit = 5
    ): array {
        if ($limit < 1 || $limit > 20) {
            throw new RuntimeException(
                'Invalid Tawaf sync batch limit'
            );
        }

        $stats = [
            'locked' => false,
            'processed' => 0,
            'synced' => 0,
            'already_synced' => 0,
            'retry_scheduled' => 0,
        ];

        if (
            !is_dir(dirname($lockPath)) ||
            is_link(dirname($lockPath)) ||
            is_link($lockPath)
        ) {
            throw new RuntimeException(
                'Secure worker lock directory unavailable'
            );
        }

        $lock = fopen($lockPath, 'c');

        if ($lock === false) {
            throw new RuntimeException(
                'Worker lock unavailable'
            );
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            $stats['locked'] = true;

            return $stats;
        }

        try {
            $now = now('UTC')->toDateTimeString();

            $leads = DB::table('tawaf_enquiries')
                ->whereIn(
                    'sheet_sync_status',
                    ['pending', 'retry']
                )
                ->where(function ($query) use ($now) {
                    $query
                        ->whereNull('sheet_next_attempt_at')
                        ->orWhere(
                            'sheet_next_attempt_at',
                            '<=',
                            $now
                        );
                })
                ->orderBy('id')
                ->limit($limit)
                ->get();

            foreach ($leads as $lead) {
                $stats['processed']++;

                $attempt = (int) $lead->sheet_sync_attempts + 1;

                try {
                    $result = $sync($lead);

                    if (!in_array(
                        $result,
                        ['synced', 'already_synced'],
                        true
                    )) {
                        throw new RuntimeException(
                            'Unexpected sync response'
                        );
                    }

                } catch (Throwable $exception) {
                    $delay = min(
                        3600,
                        60 * (2 ** min(6, $attempt - 1))
                    );

                    DB::table('tawaf_enquiries')
                        ->where('id', $lead->id)
                        ->update([
                            'sheet_sync_status' => 'retry',
                            'sheet_sync_attempts' => $attempt,

                            'sheet_next_attempt_at' =>
                                now('UTC')
                                    ->addSeconds($delay)
                                    ->toDateTimeString(),

                            'updated_at' =>
                                now('UTC')->toDateTimeString(),
                        ]);

                    $stats['retry_scheduled']++;

                    continue;
                }

                DB::table('tawaf_enquiries')
                    ->where('id', $lead->id)
                    ->update([
                        'sheet_sync_status' => 'synced',
                        'sheet_sync_attempts' => $attempt,

                        'sheet_synced_at' =>
                            now('UTC')->toDateTimeString(),

                        'sheet_next_attempt_at' => null,

                        'updated_at' =>
                            now('UTC')->toDateTimeString(),
                    ]);

                $stats[$result]++;
            }

            return $stats;

        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
