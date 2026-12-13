<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StripePaymentLinkAudit extends Command
{
    protected $signature = 'stripe:payment-link-audit {--limit=10}';

    protected $description = 'Show Stripe payment link request counts, totals, reconciliation, and latest requests.';

    public function handle(): int
    {
        if (! Schema::hasTable('payment_link_requests')) {
            $this->error('payment_link_requests table is not available. Run migrations first.');
            return self::FAILURE;
        }

        $this->info('Stripe configured: '.(filled(config('services.stripe.secret_key')) ? 'yes' : 'no'));
        $this->info('Webhook secret configured: '.(filled(config('services.stripe.webhook_secret')) ? 'yes' : 'no'));

        $counts = DB::table('payment_link_requests')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $generated = (int) ($counts['approved'] ?? 0) + (int) ($counts['link_generated'] ?? 0) + (int) ($counts['sent_to_agent'] ?? 0);
        $this->line('pending: '.(int) ($counts['pending'] ?? 0));
        $this->line('generated: '.$generated);
        foreach (['paid', 'failed', 'expired', 'cancelled', 'voided', 'rejected'] as $status) {
            $this->line("{$status}: ".(int) ($counts[$status] ?? 0));
        }

        if (Schema::hasColumn('payment_link_requests', 'reconciliation_status')) {
            $reconciliation = DB::table('payment_link_requests')
                ->selectRaw('reconciliation_status, COUNT(*) as total')
                ->where('status', 'paid')
                ->groupBy('reconciliation_status')
                ->pluck('total', 'reconciliation_status');
            $this->line('pending reconciliation: '.(int) ($reconciliation['pending'] ?? 0));
            $this->line('reconciled: '.(int) ($reconciliation['complete'] ?? 0));
        }

        $totals = DB::table('payment_link_requests')->selectRaw('
            COALESCE(SUM(gross_amount), 0) as gross_total,
            COALESCE(SUM(stripe_fee), 0) as stripe_fee_total,
            COALESCE(SUM(net_amount), 0) as net_total
        ')->first();

        $this->info('gross total: '.number_format((float) $totals->gross_total, 2));
        $this->info('stripe fee total: '.number_format((float) $totals->stripe_fee_total, 2));
        $this->info('net total: '.number_format((float) $totals->net_total, 2));

        $limit = max(1, min((int) $this->option('limit'), 50));
        $rows = DB::table('payment_link_requests')
            ->leftJoin('bookings', 'bookings.id', '=', 'payment_link_requests.booking_id')
            ->leftJoin('users as agents', 'agents.id', '=', 'payment_link_requests.agent_id')
            ->select(
                'payment_link_requests.request_no',
                'payment_link_requests.status',
                'payment_link_requests.amount',
                'payment_link_requests.currency',
                'payment_link_requests.gross_amount',
                'payment_link_requests.stripe_fee',
                'payment_link_requests.net_amount',
                'payment_link_requests.reconciliation_status',
                'payment_link_requests.invoice_pdf_path',
                'payment_link_requests.failure_reason',
                'payment_link_requests.paid_at',
                'payment_link_requests.expires_at',
                'bookings.booking_no',
                'agents.name as agent_name',
                'payment_link_requests.created_at',
            )
            ->orderByDesc('payment_link_requests.created_at')
            ->limit($limit)
            ->get();

        $this->table([
            'request_no', 'status', 'recon', 'invoice', 'amount', 'gross', 'fee', 'net', 'booking', 'agent', 'paid_at', 'expires_at', 'failure', 'created_at',
        ], $rows->map(fn ($row): array => [
            $row->request_no,
            $row->status,
            $row->reconciliation_status ?: '-',
            $row->invoice_pdf_path ? 'yes' : 'no',
            $row->amount.' '.strtoupper((string) $row->currency),
            $row->gross_amount ?: '-',
            $row->stripe_fee ?: '-',
            $row->net_amount ?: '-',
            $row->booking_no ?: '-',
            $row->agent_name ?: '-',
            $row->paid_at ?: '-',
            $row->expires_at ?: '-',
            $row->failure_reason ? mb_substr($row->failure_reason, 0, 40) : '-',
            $row->created_at,
        ])->all());

        $latestPaid = DB::table('payment_link_requests')
            ->where('status', 'paid')
            ->orderByDesc('paid_at')
            ->first();
        if ($latestPaid) {
            $this->info('latest paid request: '.$latestPaid->request_no.' invoice='.($latestPaid->invoice_pdf_path ? 'yes' : 'no').' reconciliation='.($latestPaid->reconciliation_status ?: '-'));
        }

        return self::SUCCESS;
    }
}
