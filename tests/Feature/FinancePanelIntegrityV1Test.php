<?php

namespace Tests\Feature;

use Tests\TestCase;

class FinancePanelIntegrityV1Test extends TestCase
{
    public function test_finance_panel_uses_durable_booking_editor_and_real_data_contracts(): void
    {
        $frontend = file_get_contents(resource_path('js/app.jsx'));
        $controller = file_get_contents(app_path('Http/Controllers/FinanceController.php'));
        $service = file_get_contents(app_path('Services/FinanceDashboardService.php'));
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('function financeBookingLocationState()', $frontend);
        $this->assertStringContainsString('window.addEventListener(\'popstate\'', $frontend);
        $this->assertStringContainsString('<ResourceView resource="bookings"', $frontend);
        $this->assertStringContainsString('initialRecordId={editor.bookingId}', $frontend);
        $this->assertStringContainsString('FinanceClientBookingsView session={session}', $frontend);
        $this->assertStringNotContainsString('openBookingInNewTab', $frontend);

        $this->assertStringContainsString("'data' => \$rows", $controller);
        $this->assertStringContainsString('customer_paid_source', $controller);
        $this->assertStringContainsString('supplier_payment_tracking_available', $controller);
        $this->assertStringContainsString('No supplier payment ledger exists', $controller);
        $this->assertStringNotContainsString('max(0, (float) ($booking->supplier_payable ?? 0) - (float) ($booking->ticket_cost ?? 0))', $controller);

        $this->assertStringContainsString("now('Europe/London')->toDateString()", $service);
        $this->assertStringContainsString("'profit_today' => null", $service);
        $this->assertStringContainsString("'supplier_payments_today' => null", $service);
        $this->assertStringNotContainsString("now('Asia/Karachi')", $service);
        $this->assertStringContainsString('RR_FINANCE_PANEL_INTEGRITY_V1', $css);
    }
}
