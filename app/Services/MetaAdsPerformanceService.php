<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class MetaAdsPerformanceService
{
    public function collectDate(CarbonImmutable $date): array
    {
        $targets = (array) config('meta_ads.targets', []);

        if ($targets === []) {
            throw new RuntimeException('No Meta Ads targets configured.');
        }

        $targetIds = collect($targets)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();

        $insights = $this->graph(
            'act_'.config('meta_ads.account_id').'/insights',
            [
                'fields' => implode(',', [
                    'ad_id',
                    'ad_name',
                    'spend',
                    'impressions',
                    'reach',
                    'clicks',
                    'inline_link_clicks',
                    'ctr',
                    'cpc',
                    'cpm',
                    'frequency',
                    'actions',
                ]),
                'level' => 'ad',
                'time_range' => json_encode([
                    'since' => $date->toDateString(),
                    'until' => $date->toDateString(),
                ]),
                'limit' => 500,
            ]
        );

        $statusPayload = [];

        foreach ($targetIds as $targetId) {
            $statusPayload[$targetId] = $this->graph(
                $targetId,
                [
                    'fields' => 'id,name,effective_status',
                ]
            );
        }

        $insightsById = collect($insights['data'] ?? [])
            ->keyBy(fn ($row) => (string) ($row['ad_id'] ?? ''));

        $rows = [];

        foreach ($targets as $market => $target) {
            $adId = (string) $target['id'];
            $insight = (array) ($insightsById->get($adId) ?? []);
            $status = (array) ($statusPayload[$adId] ?? []);

            $spend = (float) ($insight['spend'] ?? 0);
            $impressions = (int) ($insight['impressions'] ?? 0);
            $linkClicks = (int) ($insight['inline_link_clicks'] ?? 0);
            $leads = $this->leadCount((array) ($insight['actions'] ?? []));

            $row = [
                'report_date' => $date->toDateString(),
                'market' => (string) $market,
                'ad_id' => $adId,
                'ad_name' => (string) (
                    $status['name']
                    ?? $insight['ad_name']
                    ?? $target['label']
                    ?? $market
                ),
                'effective_status' => $status['effective_status'] ?? null,
                'spend' => round($spend, 2),
                'impressions' => $impressions,
                'reach' => (int) ($insight['reach'] ?? 0),
                'clicks' => (int) ($insight['clicks'] ?? 0),
                'link_clicks' => $linkClicks,
                'ctr' => round((float) ($insight['ctr'] ?? 0), 4),
                'link_ctr' => $impressions > 0
                    ? round(($linkClicks / $impressions) * 100, 4)
                    : 0,
                'cpc' => round((float) ($insight['cpc'] ?? 0), 4),
                'link_cpc' => $linkClicks > 0
                    ? round($spend / $linkClicks, 4)
                    : null,
                'cpm' => round((float) ($insight['cpm'] ?? 0), 4),
                'frequency' => round((float) ($insight['frequency'] ?? 0), 4),
                'leads' => $leads,
                'cpl' => $leads > 0
                    ? round($spend / $leads, 4)
                    : null,
                'raw_payload' => json_encode([
                    'status' => $status,
                    'insight' => $insight,
                ], JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ];

            DB::table('meta_ads_daily_metrics')->updateOrInsert(
                [
                    'report_date' => $row['report_date'],
                    'ad_id' => $adId,
                ],
                $row + ['created_at' => now()]
            );

            $rows[] = $row;
        }

        return $rows;
    }

    public function report(CarbonImmutable $date): string
    {
        $rows = DB::table('meta_ads_daily_metrics')
            ->whereDate('report_date', $date->toDateString())
            ->orderBy('market')
            ->get();

        if ($rows->isEmpty()) {
            throw new RuntimeException('No Meta Ads metrics found for '.$date->toDateString().'.');
        }

        $lines = [
            'RR Travels Meta Ads Daily Report',
            'Date: '.$date->format('d M Y').' (completed Europe/London day)',
            '',
        ];

        foreach ($rows as $row) {
            $baseline = $this->baseline(
                (string) $row->ad_id,
                $date->subDays(7),
                $date->subDay()
            );

            $lines[] = strtoupper((string) $row->market).' — '.$row->ad_name;
            $lines[] = 'Status: '.($row->effective_status ?: 'Unknown');
            $lines[] = 'Spend: £'.number_format((float) $row->spend, 2);
            $lines[] = 'Leads: '.(int) $row->leads;
            $lines[] = 'CPL: '.$this->money($row->cpl);
            $lines[] = 'Link CTR: '.number_format((float) $row->link_ctr, 2).'%';
            $lines[] = 'Link CPC: '.$this->money($row->link_cpc);
            $lines[] = 'Link clicks: '.(int) $row->link_clicks;
            $lines[] = '7-day baseline CPL: '.$this->money($baseline['cpl']);
            $lines[] = 'Verdict: '.$this->verdict($row, $baseline);
            $lines[] = '';
        }

        $spend = (float) $rows->sum('spend');
        $leads = (int) $rows->sum('leads');
        $cpl = $leads > 0 ? $spend / $leads : null;

        $lines[] = 'COMBINED ORIGINAL ADS';
        $lines[] = 'Spend: £'.number_format($spend, 2);
        $lines[] = 'Leads: '.$leads;
        $lines[] = 'Blended CPL: '.$this->money($cpl);
        $lines[] = '';
        $lines[] = 'Read-only monitoring: no campaign, budget or ad changes were made automatically.';

        return implode(PHP_EOL, $lines);
    }

    public function sendReport(CarbonImmutable $date, string $report): void
    {
        $email = trim((string) config('meta_ads.report_email'));

        if ($email === '') {
            throw new RuntimeException('META_ADS_REPORT_EMAIL is not configured.');
        }

        Mail::raw($report, function ($message) use ($email, $date) {
            $message
                ->to($email)
                ->subject('RR Travels Meta Ads Daily Report | '.$date->toDateString());
        });
    }

    private function baseline(
        string $adId,
        CarbonImmutable $from,
        CarbonImmutable $to
    ): array {
        $rows = DB::table('meta_ads_daily_metrics')
            ->where('ad_id', $adId)
            ->whereBetween('report_date', [
                $from->toDateString(),
                $to->toDateString(),
            ])
            ->get();

        $spend = (float) $rows->sum('spend');
        $leads = (int) $rows->sum('leads');

        return [
            'days' => $rows->count(),
            'spend' => $spend,
            'leads' => $leads,
            'cpl' => $leads > 0 ? $spend / $leads : null,
        ];
    }

    private function verdict(object $row, array $baseline): string
    {
        $spend = (float) $row->spend;
        $leads = (int) $row->leads;
        $cpl = $row->cpl === null ? null : (float) $row->cpl;
        $baselineCpl = $baseline['cpl'];

        if ($leads === 0) {
            return $spend >= 5
                ? 'Review — £'.number_format($spend, 2).' spent with no leads.'
                : 'Low-volume day — wait for more data.';
        }

        if ($baselineCpl === null || $baseline['days'] < 3) {
            return 'Collecting baseline — no change recommended yet.';
        }

        $change = (($cpl - $baselineCpl) / $baselineCpl) * 100;

        if ($change <= -15) {
            return 'Improving — CPL '.number_format(abs($change), 1).'% below recent baseline.';
        }

        if ($change >= 20) {
            return 'Worse — CPL '.number_format($change, 1).'% above recent baseline; review delivery.';
        }

        return 'Stable — no action needed.';
    }

    private function leadCount(array $actions): int
    {
        foreach (['onsite_conversion.lead_grouped', 'lead'] as $type) {
            foreach ($actions as $action) {
                if (($action['action_type'] ?? null) === $type) {
                    return (int) round((float) ($action['value'] ?? 0));
                }
            }
        }

        foreach ($actions as $action) {
            if (str_contains(
                strtolower((string) ($action['action_type'] ?? '')),
                'lead'
            )) {
                return (int) round((float) ($action['value'] ?? 0));
            }
        }

        return 0;
    }

    private function graph(string $path, array $query): array
    {
        $token = trim((string) config('meta_ads.access_token'));
        $account = trim((string) config('meta_ads.account_id'));
        $version = trim((string) config('meta_ads.graph_version'));

        if ($token === '' || $account === '' || $version === '') {
            throw new RuntimeException('Meta Ads API configuration is incomplete.');
        }

        $url = 'https://graph.facebook.com/'.$version.'/'.ltrim($path, '/');

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(30)
            ->retry(2, 500)
            ->get($url, $query);

        if (! $response->successful()) {
            $message = (string) data_get(
                $response->json(),
                'error.message',
                'Meta Ads API request failed.'
            );

            throw new RuntimeException($message);
        }

        return (array) $response->json();
    }

    private function money($value): string
    {
        return $value === null
            ? '-'
            : '£'.number_format((float) $value, 2);
    }
}
