<?php

namespace App\Console\Commands;

use App\Services\StripePaymentLinkService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ExpireStripeShortPaymentLinks extends Command
{
    protected $signature = 'payment-links:expire-short-links';

    protected $description = 'Deactivate expired one-time Stripe Payment Links';

    public function handle(StripePaymentLinkService $stripe): int
    {
        if (
            ! Schema::hasTable('payment_link_requests')
            || ! Schema::hasColumn('payment_link_requests', 'stripe_payment_link_id')
        ) {
            return self::SUCCESS;
        }

        $rows = DB::table('payment_link_requests')
            ->where('status', 'approved')
            ->whereNotNull('stripe_payment_link_id')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->limit(100)
            ->get();

        $expired = 0;
        $failed = 0;

        foreach ($rows as $row) {
            try {
                $stripe->deactivatePaymentLink($row->stripe_payment_link_id);

                $updated = DB::table('payment_link_requests')
                    ->where('id', $row->id)
                    ->where('status', 'approved')
                    ->update([
                        'status' => 'expired',
                        'stripe_payment_status' => 'expired',
                        'updated_at' => now(),
                    ]);

                if ($updated > 0) {
                    $expired++;
                    $this->recordEvent((int) $row->id);
                }
            } catch (\Throwable $exception) {
                $failed++;

                Log::warning('Stripe short Payment Link expiry failed.', [
                    'request_id' => $row->id,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $this->line("Expired={$expired} Failed={$failed}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function recordEvent(int $requestId): void
    {
        if (! Schema::hasTable('payment_link_request_events')) {
            return;
        }

        DB::table('payment_link_request_events')->insert([
            'payment_link_request_id' => $requestId,
            'user_id' => null,
            'event_type' => 'expired',
            'message' => 'Stripe short payment link expired automatically.',
            'payload' => json_encode(['source' => 'scheduled_expiry']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
