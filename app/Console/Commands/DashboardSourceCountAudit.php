<?php

namespace App\Console\Commands;

use App\Services\CrmOverviewService;
use App\Services\LeadControlStatsService;
use App\Services\LeadIdentityService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SplFileObject;

class DashboardSourceCountAudit extends Command
{
    protected $signature = 'dashboard:source-count-audit {--date=today : Date to audit, or today}';

    protected $description = 'Compare dashboard lead source counts against Lead Control and Google Sheet import activity';

    public function handle(LeadIdentityService $leadIdentity, LeadControlStatsService $leadControlStats, CrmOverviewService $overview): int
    {
        if (! Schema::hasTable('crm_leads')) {
            $this->error('crm_leads table is missing.');

            return self::FAILURE;
        }

        $date = $this->resolveDate((string) $this->option('date'));
        $from = $date->startOfDay();
        $to = $from->addDay();
        $dateExpression = $leadControlStats->effectiveDateExpression();
        $dateString = $from->toDateString();

        $leadControlBase = $leadControlStats->baseQuery([
            'source' => 'all_separated',
            'date_from' => $dateString,
            'date_to' => $dateString,
        ], null, true);
        $leadControlTop = $leadControlStats->topStats(clone $leadControlBase);
        $dashboard = $overview->summary([
            'date_from' => $dateString,
            'date_to' => $dateString,
        ]);
        $dashboardStats = $dashboard['stats'];

        $googleSheetToday = $leadIdentity->countUnique(
            $this->dateRange(DB::table('crm_leads')->where('source', 'google_sheet'), $dateExpression, $from, $to)
        );

        $comparisonRows = [
            $this->comparisonRow('Lead Control new leads / Dashboard total leads', $leadControlTop['new'], $dashboardStats['selected_total_leads']),
            $this->comparisonRow('Lead Control unassigned / Dashboard unassigned', $leadControlTop['unassigned'], $dashboardStats['unassigned_leads']),
            $this->comparisonRow('WhatsApp today', $leadControlTop['today_whatsapp'], $dashboardStats['selected_whatsapp_leads']),
            $this->comparisonRow('Meta Ads today', $leadControlTop['today_meta_ads'], $dashboardStats['selected_meta_ads_leads']),
            $this->comparisonRow('Google Sheet today', $googleSheetToday, $dashboardStats['selected_google_sheet_leads']),
        ];
        $hasMismatch = collect($comparisonRows)->contains(fn ($row) => $row['mismatch'] === 'yes');

        $groups = [
            'whatsapp' => ['label' => 'WhatsApp', 'sources' => ['whatsapp', 'whatsapp_campaign_response']],
            'meta_ads' => ['label' => 'Meta Ads', 'sources' => ['meta_ads']],
            'google_sheet' => ['label' => 'Google Sheet', 'sources' => ['google_sheet']],
            'legacy_manual' => ['label' => 'Other / Legacy', 'sources' => null],
        ];
        $knownSources = ['whatsapp', 'whatsapp_campaign_response', 'meta_ads', 'google_sheet'];
        $rows = [];

        foreach ($groups as $group) {
            $base = DB::table('crm_leads');
            if ($group['sources'] === null) {
                $base->whereNotIn('crm_leads.source', $knownSources);
            } else {
                $base->whereIn('crm_leads.source', $group['sources']);
            }

            $sourceDate = $this->dateRange(clone $base, $dateExpression, $from, $to);
            $importedToday = Schema::hasColumn('crm_leads', 'imported_at')
                ? (clone $base)->where('crm_leads.imported_at', '>=', $from->toDateTimeString())->where('crm_leads.imported_at', '<', $to->toDateTimeString())->count()
                : 0;
            $createdToday = (clone $base)->where('crm_leads.created_at', '>=', $from->toDateTimeString())->where('crm_leads.created_at', '<', $to->toDateTimeString())->count();

            $rows[] = [
                'source' => $group['label'],
                'source_date_count' => (int) $sourceDate->count(),
                'imported_at_activity' => (int) $importedToday,
                'created_at_count' => (int) $createdToday,
                'canonical_unique' => $leadIdentity->countUnique($this->dateRange(clone $base, $dateExpression, $from, $to)),
                'raw_rows_all' => (int) (clone $base)->count(),
            ];
        }

        $this->info('Dashboard source count audit for '.$dateString);
        $this->line('Dashboard Today totals must match Lead Control canonical counts. Google Sheet sync activity is reported separately.');
        $this->table(['metric', 'lead_control', 'dashboard', 'mismatch'], $comparisonRows);
        $this->line('Mismatch: '.($hasMismatch ? 'yes' : 'no'));

        $this->line('Source-date counts use actual inquiry date. Import activity uses imported_at and must not be treated as new leads.');
        $this->table(['source', 'source_date_count', 'imported_at_activity', 'created_at_count', 'canonical_unique', 'raw_rows_all'], $rows);

        $this->line('Google Sheet sync health:');
        $this->table(['metric', 'value'], $this->googleSheetRows($from, $to));

        return $hasMismatch ? self::FAILURE : self::SUCCESS;
    }

    private function comparisonRow(string $metric, int|float $leadControl, int|float $dashboard): array
    {
        return [
            'metric' => $metric,
            'lead_control' => (string) $leadControl,
            'dashboard' => (string) $dashboard,
            'mismatch' => ((float) $leadControl === (float) $dashboard) ? 'no' : 'yes',
        ];
    }

    private function resolveDate(string $input): CarbonImmutable
    {
        if ($input === '' || strtolower($input) === 'today') {
            return CarbonImmutable::now('Asia/Karachi');
        }

        return CarbonImmutable::parse($input, 'Asia/Karachi');
    }

    private function dateRange(Builder $query, string $dateExpression, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $query
            ->whereRaw($dateExpression.' >= ?', [$from->toDateTimeString()])
            ->whereRaw($dateExpression.' < ?', [$to->toDateTimeString()]);
    }

    private function googleSheetRows(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $base = DB::table('crm_leads')->where('source', 'google_sheet');
        $hasImportedAt = Schema::hasColumn('crm_leads', 'imported_at');
        $syncedToday = $hasImportedAt
            ? (clone $base)->where('imported_at', '>=', $from->toDateTimeString())->where('imported_at', '<', $to->toDateTimeString())->count()
            : 0;
        $newToday = $hasImportedAt
            ? (clone $base)->where('imported_at', '>=', $from->toDateTimeString())->where('imported_at', '<', $to->toDateTimeString())->where('created_at', '>=', $from->toDateTimeString())->where('created_at', '<', $to->toDateTimeString())->count()
            : (clone $base)->where('created_at', '>=', $from->toDateTimeString())->where('created_at', '<', $to->toDateTimeString())->count();
        $csvPath = storage_path('app/imports/google-sheet-leads.csv');

        return [
            ['CSV last modified time', is_file($csvPath) ? date('Y-m-d H:i:s', (int) filemtime($csvPath)) : 'Not found'],
            ['Last import time', $hasImportedAt ? ((clone $base)->max('imported_at') ?: 'Not tracked') : ((clone $base)->max('updated_at') ?: 'Not tracked')],
            ['Detected CSV rows', is_file($csvPath) ? $this->countCsvDataRows($csvPath) : 'CSV not found'],
            ['Imported new today', (int) $newToday],
            ['Updated existing today', max(0, (int) $syncedToday - (int) $newToday)],
            ['Synced today', (int) $syncedToday],
            ['Skipped rows', 'Not persisted by importer'],
        ];
    }

    private function countCsvDataRows(string $path): int
    {
        $rows = 0;
        $file = new SplFileObject($path);

        while (! $file->eof()) {
            if (trim((string) $file->fgets()) !== '') {
                $rows++;
            }
        }

        return max(0, $rows - 1);
    }
}
