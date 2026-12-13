<?php

namespace App\Console\Commands;

use App\Services\MetaAdsPerformanceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class MetaAdsDailyReport extends Command
{
    protected $signature = 'meta-ads:daily-report
        {--date= : Europe/London report date YYYY-MM-DD}
        {--backfill=0 : Backfill this many completed days before reporting}
        {--no-mail : Do not send the report email}';

    protected $description = 'Collect and email the RR Travels Gambia/Lagos Meta Ads daily performance report';

    public function handle(MetaAdsPerformanceService $service): int
    {
        try {
            $timezone = (string) config('meta_ads.timezone', 'Europe/London');
            $today = CarbonImmutable::now($timezone)->startOfDay();

            $date = $this->option('date')
                ? CarbonImmutable::parse((string) $this->option('date'), $timezone)->startOfDay()
                : $today->subDay();

            $backfill = max(0, min((int) $this->option('backfill'), 60));

            if ($backfill > 0) {
                for ($daysAgo = $backfill; $daysAgo >= 1; $daysAgo--) {
                    $backfillDate = $today->subDays($daysAgo);
                    $service->collectDate($backfillDate);
                    $this->line('COLLECTED='.$backfillDate->toDateString());
                }
            } else {
                $service->collectDate($date);
            }

            $report = $service->report($date);

            $this->newLine();
            $this->line($report);

            if (! $this->option('no-mail')) {
                $service->sendReport($date, $report);
                $this->newLine();
                $this->info('MAIL_SENT=SUCCESS');
                $this->line('REPORT_EMAIL='.config('meta_ads.report_email'));
            }

            $this->info('DAILY_REPORT=SUCCESS');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('DAILY_REPORT=FAILED');
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
