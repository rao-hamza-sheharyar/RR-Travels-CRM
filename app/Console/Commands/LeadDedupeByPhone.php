<?php

namespace App\Console\Commands;

use App\Services\LeadPhoneDedupeService;
use Illuminate\Console\Command;

class LeadDedupeByPhone extends Command
{
    protected $signature = 'leads:dedupe-by-phone {--phone=} {--all} {--dry-run}';
    protected $description = 'Merge duplicate CRM leads by normalized phone while preserving source badges and history.';

    public function handle(LeadPhoneDedupeService $dedupe): int
    {
        $phone = (string) ($this->option('phone') ?? '');
        $all = (bool) $this->option('all');
        $dryRun = (bool) $this->option('dry-run');

        if (! $all && trim($phone) === '') {
            $this->error('Provide --phone="+447..." or --all.');
            return self::FAILURE;
        }

        $summary = $dedupe->reconcile($all ? null : $phone, ! $dryRun);
        $this->info('mode: '.($dryRun ? 'dry-run' : 'apply'));
        $this->info('duplicate_phone_groups: '.$summary['groups']);
        $this->info('duplicate_leads_found: '.$summary['duplicates']);
        $this->info('duplicate_leads_merged: '.$summary['merged']);

        if (! empty($summary['samples'])) {
            $this->table(
                ['phone', 'canonical_id', 'duplicate_ids', 'sources'],
                collect($summary['samples'])->take(25)->map(fn (array $row) => [
                    $row['phone'],
                    $row['canonical_id'],
                    implode(',', $row['duplicate_ids']),
                    implode(',', $row['sources']),
                ])->all()
            );
        }

        return self::SUCCESS;
    }
}
