<?php

namespace App\Console\Commands;

use App\Services\StripePaymentLinkReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StripePaymentLinkReconcile extends Command
{
    protected $signature = 'stripe:payment-link-reconcile {--request-no=} {--id=}';

    protected $description = 'Re-sync Stripe fee/net data and regenerate the paid payment link receipt PDF.';

    public function handle(StripePaymentLinkReconciliationService $reconciliation): int
    {
        if (! Schema::hasTable('payment_link_requests')) {
            $this->error('payment_link_requests table is not available. Run migrations first.');
            return self::FAILURE;
        }

        $query = DB::table('payment_link_requests');
        if (filled($this->option('id'))) {
            $query->where('id', (int) $this->option('id'));
        } elseif (filled($this->option('request-no'))) {
            $query->where('request_no', (string) $this->option('request-no'));
        } else {
            $this->error('Pass --request-no=PLR-1001 or --id=123.');
            return self::FAILURE;
        }

        $row = $query->first();
        if (! $row) {
            $this->error('Payment link request not found.');
            return self::FAILURE;
        }

        if ($row->status !== 'paid') {
            $this->error('Only paid requests can be reconciled. Current status: '.$row->status);
            return self::FAILURE;
        }

        $fresh = $reconciliation->reconcile($row, true);
        $this->table(['field', 'value'], [
            ['request_no', $fresh->request_no],
            ['status', $fresh->status],
            ['reconciliation_status', $fresh->reconciliation_status ?? '-'],
            ['gross_amount', $fresh->gross_amount ?? '-'],
            ['stripe_fee', $fresh->stripe_fee ?? '-'],
            ['net_amount', $fresh->net_amount ?? '-'],
            ['stripe_charge_id', $fresh->stripe_charge_id ?? '-'],
            ['balance_transaction_id', $fresh->balance_transaction_id ?? '-'],
            ['invoice_pdf_path', $fresh->invoice_pdf_path ?? '-'],
            ['invoice_generated_at', $fresh->invoice_generated_at ?? '-'],
            ['reconciliation_error', $fresh->reconciliation_error ?? '-'],
        ]);

        return ($fresh->reconciliation_status ?? null) === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
