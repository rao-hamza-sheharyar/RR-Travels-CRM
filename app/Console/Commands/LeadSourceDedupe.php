<?php

namespace App\Console\Commands;

use App\Services\LeadIdentityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LeadSourceDedupe extends Command
{
    protected $signature = 'leads:source-dedupe {--dry-run} {--apply}';
    protected $description = 'Report duplicate lead source rows by canonical identity without deleting raw import data.';

    public function handle(LeadIdentityService $identity): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;
        $groups = $identity->duplicatePhoneGroups(null, 25);

        $this->info('mode: '.($dryRun ? 'dry-run' : 'apply'));
        $this->info('raw_lead_rows: '.DB::table('crm_leads')->count());
        $this->info('unique_lead_count: '.$identity->countUnique(DB::table('crm_leads')));
        $this->info('duplicate_phone_groups: '.$identity->duplicatePhoneGroups(null, 100000)->count());

        if ($groups->isNotEmpty()) {
            $this->table(
                ['normalized_phone', 'raw_rows', 'sources'],
                $groups->map(fn ($row) => [(string) $row->normalized_phone, (int) $row->raw_rows, (string) $row->sources])->all()
            );
        }

        $this->warn('No raw lead rows were deleted. Dashboard and Lead Control now use canonical unique counts; raw source payloads remain preserved for audit.');

        return self::SUCCESS;
    }
}
