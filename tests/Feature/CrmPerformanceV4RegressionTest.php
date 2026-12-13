<?php

namespace Tests\Feature;

use Tests\TestCase;

class CrmPerformanceV4RegressionTest extends TestCase
{
    public function test_booking_sql_prefilter_is_present(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/CrmController.php'
                )
            );

        $this->assertStringContainsString(
            'CRM_BOOKING_SQL_PREFILTER_V4_20261008',
            $source
        );

        $this->assertStringContainsString(
            "'booking_no',",
            $source
        );

        $this->assertStringContainsString(
            "'LEGACY-%'",
            $source
        );
    }

    public function test_finance_250_page_size_is_enabled(): void
    {
        $controller =
            file_get_contents(
                app_path(
                    'Http/Controllers/FinanceController.php'
                )
            );

        $frontend =
            file_get_contents(
                resource_path(
                    'js/app.jsx'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_CLIENT_BOOKINGS_PAGE_250_V4_20261008',
            $controller
        );

        $this->assertStringContainsString(
            '[25, 50, 100, 250]',
            $controller
        );

        $this->assertStringContainsString(
            'FINANCE_CLIENT_BOOKINGS_SINGLE_REQUEST_V4_20261008',
            $frontend
        );

        $this->assertStringContainsString(
            "'250'",
            $frontend
        );
    }

    public function test_previous_fast_paths_remain_present(): void
    {
        $crm =
            file_get_contents(
                app_path(
                    'Http/Controllers/CrmController.php'
                )
            );

        $finance =
            file_get_contents(
                app_path(
                    'Services/FinanceLedgerService.php'
                )
            );

        $this->assertStringContainsString(
            'CRM_CORE_PERFORMANCE_V2_20261008',
            $crm
        );

        $this->assertStringContainsString(
            'CRM_BOOKING_LIST_FAST_V2_20261008',
            $crm
        );

        $this->assertStringContainsString(
            'CRM_PAYMENT_ENRICH_BATCH_V2_20261008',
            $crm
        );

        $this->assertStringContainsString(
            'FINANCE_LEDGER_AVAILABILITY_CACHE_V1_20261008',
            $finance
        );
    }
}
