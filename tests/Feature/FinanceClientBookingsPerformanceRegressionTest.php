<?php

namespace Tests\Feature;

use App\Services\FinanceLedgerService;
use Illuminate\Support\Collection;
use Tests\TestCase;

class FinanceClientBookingsPerformanceRegressionTest extends TestCase
{
    public function test_batch_supplier_due_matches_single_booking_logic(): void
    {
        $service =
            app(
                FinanceLedgerService::class
            );

        $bookings =
            collect([
                (object) [
                    'id' => 91001,
                    'flight_supplier' =>
                        'Supplier A',
                    'supplier_payable' =>
                        150,
                    'visa_supplier_payable' =>
                        25,
                ],

                (object) [
                    'id' => 91002,
                    'flight_supplier' =>
                        null,
                    'supplier_payable' =>
                        0,
                    'visa_supplier_payable' =>
                        0,
                ],
            ]);

        $batch =
            $service
                ->bookingSupplierDueMap(
                    $bookings
                );

        foreach ($bookings as $booking) {
            $this->assertArrayHasKey(
                $booking->id,
                $batch
            );

            $this->assertEquals(
                $service
                    ->bookingSupplierDue(
                        $booking
                    ),
                $batch[$booking->id]
            );
        }
    }

    public function test_finance_controller_no_longer_queries_supplier_due_per_row(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/FinanceController.php'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_CLIENT_BOOKINGS_BATCH_SUPPLIER_DUE_V1_20261008',
            $source
        );

        $this->assertStringContainsString(
            'bookingSupplierDueMap(',
            $source
        );

        $this->assertStringNotContainsString(
            '$this->ledger->bookingSupplierDue($booking)',
            $source
        );
    }

    public function test_finance_frontend_uses_safe_api_page_size(): void
    {
        $source =
            file_get_contents(
                resource_path(
                    'js/app.jsx'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_CLIENT_BOOKINGS_SAFE_PAGE_SIZE_V1_20261008',
            $source
        );

        $this->assertStringContainsString(
            "per_page:\n                            '25'",
            $source
        );
    }
}
