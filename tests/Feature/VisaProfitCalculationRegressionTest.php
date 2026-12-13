<?php

namespace Tests\Feature;

use App\Services\FinanceLedgerService;
use ReflectionMethod;
use Tests\TestCase;

class VisaProfitCalculationRegressionTest extends TestCase
{
    public function test_visa_supplier_payable_is_included_in_finance_cost(): void
    {
        $service = app(FinanceLedgerService::class);

        $method = new ReflectionMethod(
            FinanceLedgerService::class,
            'bookingCost'
        );

        $booking = (object) [
            'ticket_cost' => 0,
            'supplier_payable' => 0,
            'basic_cost' => 0,
            'tax_cost' => 0,
            'apc_cost' => 0,
            'safi_cost' => 0,
            'additional_expenses' => 0,
            'bank_fee' => 0,
            'card_fee' => 0,
            'misc_fee' => 0,

            'visa_supplier_payable' => 90.60,
            'visa_basic_cost' => 0,
            'visa_tax_cost' => 0,
            'visa_apc_cost' => 0,
            'visa_safi_cost' => 0,
        ];

        $cost = (float) $method->invoke(
            $service,
            $booking
        );

        $this->assertEqualsWithDelta(
            90.60,
            $cost,
            0.001
        );

        $this->assertEqualsWithDelta(
            69.40,
            160.00 - $cost,
            0.001
        );
    }

    public function test_booking_and_profit_sheet_sources_include_visa_cost(): void
    {
        $frontend = file_get_contents(
            resource_path('js/app.jsx')
        );

        $profitController = file_get_contents(
            app_path(
                'Http/Controllers/'
                .'FinanceAgentProfitSheetController.php'
            )
        );

        $this->assertStringContainsString(
            'VISA_PROFIT_CALC_UNIVERSAL_V1_20261006',
            $frontend
        );

        $this->assertStringContainsString(
            'recordedVisaSupplierPayable',
            $frontend
        );

        $this->assertStringContainsString(
            'VISA_AGENT_PROFIT_COST_V1_20261006',
            $profitController
        );

        $this->assertStringContainsString(
            "'visa_supplier_payable'",
            $profitController
        );
    }
}
