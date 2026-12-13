<?php

namespace App\Console\Commands;

use App\Services\StripePaymentLinkService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ExpireStripePaymentLinks extends Command
{
    protected $signature = 'stripe:expire-payment-links {--dry-run}';

    protected $description = 'Expire unpaid Stripe Checkout Sessions whose CRM expiry time has passed.';

    public function handle(StripePaymentLinkService $stripe): int
    {
        if (! Schema::hasTable('payment_link_requests')) {
            $this->error('payment_link_requests table is not available.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $rows = DB::table('payment_link_requests')
            ->whereIn('status', ['approved', 'link_generated', 'sent_to_agent'])
            ->whereNotNull('stripe_checkout_session_id')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->get();

        $expired = 0;
        $errors = 0;

        foreach ($rows as $row) {
            if (! $dryRun) {
                try {
                    $stripe->expireCheckoutSession($row->stripe_checkout_session_id);
                } catch (\Throwable $exception) {
                    $errors++;
                    $this->warn("{$row->request_no}: Stripe expire failed: {$exception->getMessage()}");
                }

                DB::table('payment_link_requests')->where('id', $row->id)->update([
                    'status' => 'expired',
                    'failure_reason' => 'Payment link expired.',
                    'updated_at' => now(),
                ]);
            }
            $expired++;
        }

        $this->info(($dryRun ? 'Would expire' : 'Expired').": {$expired}");
        $this->info("Errors: {$errors}");

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}