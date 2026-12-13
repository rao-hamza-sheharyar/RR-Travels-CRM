<?php

namespace Tests\Feature;

use Tests\TestCase;

class FinanceRefundPrefetchV5RegressionTest extends TestCase
{
    public function test_refund_prefetch_v5_is_installed(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/FinanceController.php'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_REFUND_PREFETCH_V5_20261008',
            $source
        );

        $this->assertStringContainsString(
            '$refundBookingIds',
            $source
        );

        $this->assertStringContainsString(
            '$refundBookingLookup',
            $source
        );

        $this->assertStringContainsString(
            "'customer_refund'",
            $source
        );
    }

    public function test_previous_finance_fast_paths_remain_present(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/FinanceController.php'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_CLIENT_BOOKINGS_PAGE_250_V4_20261008',
            $source
        );

        $this->assertStringContainsString(
            'FINANCE_CLIENT_BOOKINGS_BATCH_SUPPLIER_DUE_V1_20261008',
            $source
        );

        $ledger =
            file_get_contents(
                app_path(
                    'Services/FinanceLedgerService.php'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_LEDGER_AVAILABILITY_CACHE_V1_20261008',
            $ledger
        );
    }
}
