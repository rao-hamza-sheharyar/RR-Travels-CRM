<?php

namespace Tests\Feature;

use App\Services\FinanceLedgerService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinancePerformanceV3RegressionTest extends TestCase
{
    public function test_finance_availability_is_cached_per_service_instance(): void
    {
        $service =
            new FinanceLedgerService();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $first =
            $service->available();

        $queriesAfterFirst =
            count(
                DB::getQueryLog()
            );

        $second =
            $service->available();

        $queriesAfterSecond =
            count(
                DB::getQueryLog()
            );

        DB::disableQueryLog();

        $this->assertSame(
            $first,
            $second
        );

        $this->assertSame(
            $queriesAfterFirst,
            $queriesAfterSecond
        );
    }

    public function test_finance_batch_supplier_due_fix_is_still_present(): void
    {
        $finance =
            file_get_contents(
                app_path(
                    'Http/Controllers/FinanceController.php'
                )
            );

        $ledger =
            file_get_contents(
                app_path(
                    'Services/FinanceLedgerService.php'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_CLIENT_BOOKINGS_BATCH_SUPPLIER_DUE_V1_20261008',
            $finance
        );

        $this->assertStringContainsString(
            'FINANCE_SUPPLIER_DUE_BATCH_V1_20261008',
            $ledger
        );

        $this->assertStringContainsString(
            'FINANCE_LEDGER_AVAILABILITY_CACHE_V1_20261008',
            $ledger
        );
    }
}
