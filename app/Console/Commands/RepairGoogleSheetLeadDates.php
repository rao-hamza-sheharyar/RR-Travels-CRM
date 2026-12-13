<?php

namespace App\Console\Commands;

use App\Services\LeadSourceDateResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RepairGoogleSheetLeadDates extends Command
{
    protected $signature = 'google-sheet:repair-lead-dates {--dry-run : Inspect repairs without changing data}';
    protected $description = 'Repair Google Sheet/Meta lead first inquiry dates from stored source payloads';

    public function handle(LeadSourceDateResolver $dates): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $hasPayload = Schema::hasColumn('crm_leads', 'source_payload');
        $hasImportedAt = Schema::hasColumn('crm_leads', 'imported_at');
        $checked = $repaired = $skipped = 0;
        $repairs = [];

        DB::table('crm_leads')
            ->whereIn('source', ['google_sheet', 'meta_lead_form'])
            ->orderBy('id')
            ->eachById(function (object $lead) use ($dates, $hasPayload, $hasImportedAt, &$checked, &$repaired, &$skipped, &$repairs): void {
                $checked++;
                $payload = $hasPayload ? $this->decodePayload($lead->source_payload ?? null) : [];
                $sourceDate = $payload ? $dates->fromRow($payload) : null;
                $reason = 'source_payload';

                if (! $sourceDate && $this->canUseCreatedAtFallback($lead, $hasImportedAt)) {
                    $sourceDate = $dates->parse($lead->created_at);
                    $reason = 'created_at_fallback';
                }

                if (! $sourceDate) {
                    $skipped++;
                    return;
                }

                $before = $lead->first_inquiry_at ? $dates->parse($lead->first_inquiry_at)?->toDateTimeString() : null;
                $after = $sourceDate->toDateTimeString();
                if ($before === $after) {
                    return;
                }

                $repaired++;
                $repairs[] = [
                    'id' => $lead->id,
                    'source' => $lead->source,
                    'source_record_id' => $lead->source_record_id,
                    'before' => $before,
                    'after' => $after,
                    'reason' => $reason,
                ];
            });

        $this->line('Total checked: '.$checked);
        $this->line(($dryRun ? 'Would repair: ' : 'Total repaired: ').$repaired);
        $this->line('Skipped because no source date: '.$skipped);
        $this->table(['id', 'source', 'source_record_id', 'before', 'after', 'reason'], array_slice($repairs, 0, 10));

        if ($dryRun || $repairs === []) {
            return self::SUCCESS;
        }

        $backupTable = 'crm_leads_backup_google_sheet_dates_'.now()->format('Ymd_His');
        $ids = collect($repairs)->pluck('id')->all();
        DB::statement('CREATE TABLE '.$backupTable.' AS SELECT * FROM crm_leads WHERE id IN ('.implode(',', array_map('intval', $ids)).')');

        foreach ($repairs as $repair) {
            DB::table('crm_leads')->where('id', $repair['id'])->update([
                'first_inquiry_at' => $repair['after'],
                'last_message_at' => $repair['after'],
                'updated_at' => now(),
            ]);
        }

        $this->info('Backup table created: '.$backupTable);

        return self::SUCCESS;
    }

    private function decodePayload(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        $decoded = json_decode((string) $payload, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function canUseCreatedAtFallback(object $lead, bool $hasImportedAt): bool
    {
        if (! $lead->created_at || ! $lead->first_inquiry_at) {
            return false;
        }

        $importMarker = $hasImportedAt && $lead->imported_at ? $lead->imported_at : ($lead->updated_at ?? null);

        return $importMarker
            && substr((string) $lead->first_inquiry_at, 0, 10) === substr((string) $importMarker, 0, 10)
            && substr((string) $lead->created_at, 0, 10) < substr((string) $lead->first_inquiry_at, 0, 10);
    }
}
