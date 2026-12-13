<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdvancedFinanceUiRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_page_uses_latest_cache_busted_ledger_script(): void
    {
        $finance = User::factory()->create([
            'role' => 'Finance Team',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $this->actingAs($finance)
            ->get('/finance/dashboard')
            ->assertOk()
            ->assertSee(
                '/js/finance-ledger-suite-v1.js?v=20261009-v71b3',
                false
            );
    }

    public function test_injected_finance_controls_cannot_submit_a_parent_form(): void
    {
        $script = file_get_contents(
            public_path('js/finance-ledger-suite-v1.js')
        );

        $this->assertStringContainsString(
            'RR_FINANCE_LEDGER_SUITE_V2',
            $script
        );

        $this->assertMatchesRegularExpression(
            '/<button\s+type="button"[^>]*id="rr-finance-refresh"/s',
            $script
        );

        $this->assertMatchesRegularExpression(
            '/<button\s+type="button"[^>]*id="rr-save-supplier-payment"/s',
            $script
        );

        $this->assertMatchesRegularExpression(
            '/<button\s+type="button"[^>]*id="rr-save-expense"/s',
            $script
        );

        $this->assertMatchesRegularExpression(
            '/<button\s+type="button"[^>]*id="rr-save-supplier"/s',
            $script
        );

        $this->assertStringNotContainsString(
            '<form',
            $script
        );
    }
}
