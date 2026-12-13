<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceClientBookingsRuntimeGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_pages_load_read_only_rescue_before_invoice_navigation(): void
    {
        $finance = User::factory()->create([
            'role' => 'Finance Team',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $response = $this->actingAs($finance)->get('/finance/bookings');

        $response->assertOk();
        $html = $response->getContent();
        $rescue = '<script src="/js/finance-client-bookings-rescue-v3.js"></script>';
        $invoice = '<script src="/js/finance-invoice-navigation-v1.js"></script>';

        $this->assertStringContainsString($rescue, $html);
        $this->assertStringContainsString($invoice, $html);
        $this->assertStringNotContainsString('finance-client-bookings-guard-v1.js', $html);
        $this->assertLessThan(strpos($html, $invoice), strpos($html, $rescue));
    }

    public function test_rescue_uses_read_only_all_bookings_endpoint_and_only_mounts_on_error(): void
    {
        $script = file_get_contents(public_path('js/finance-client-bookings-rescue-v3.js'));

        $this->assertStringContainsString("const errorText = 'Unable to load this finance section. Please refresh or contact admin.';", $script);
        $this->assertStringContainsString("status: 'all'", $script);
        $this->assertStringContainsString('/api/finance/bookings?', $script);
        $this->assertStringContainsString('params.toString()', $script);
        $this->assertStringContainsString("credentials: 'same-origin'", $script);
        $this->assertStringContainsString('data-testid="finance-client-bookings-rescue"', $script);
        $this->assertStringContainsString('All real CRM bookings including agent-created and admin-created records.', $script);
    }

    public function test_rescue_does_not_monkeypatch_fetch_or_auto_click_react_tabs(): void
    {
        $script = file_get_contents(public_path('js/finance-client-bookings-rescue-v3.js'));

        $this->assertStringNotContainsString('window.fetch =', $script);
        $this->assertStringNotContainsString('allButton.click()', $script);
        $this->assertStringNotContainsString('window.history.pushState =', $script);
        $this->assertStringContainsString('window.open(`/finance/bookings?', $script);
        $this->assertStringContainsString("'_blank', 'noopener'", $script);
    }
}
