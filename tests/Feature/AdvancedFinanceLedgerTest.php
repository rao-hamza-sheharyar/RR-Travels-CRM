<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdvancedFinanceLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_payment_affects_live_balance_only_after_admin_approval(): void
    {
        $finance = $this->user('Finance Team', 'Finance User');
        $admin = $this->user('Admin', 'Admin User');
        $bookingId = $this->booking($admin, 'LEDGER01', 600, 400, 350);

        $created = $this->actingAs($finance)->postJson('/api/finance/advanced/supplier-transactions', [
            'supplier_name' => 'Brightsun Travels',
            'booking_id' => $bookingId,
            'entry_type' => 'payment',
            'amount' => 150,
            'transaction_date' => '2026-07-18',
            'payment_method' => 'Bank Transfer',
            'reference' => 'SUP-PAY-001',
        ])->assertCreated()->assertJsonPath('status', 'pending');

        $entryId = (int) $created->json('id');

        $this->actingAs($finance)
            ->getJson('/api/finance/advanced/overview?from=2026-07-18&to=2026-07-18')
            ->assertOk()
            ->assertJsonPath('summary.supplier_payments', 0)
            ->assertJsonPath('suppliers.0.outstanding', 400);

        $this->actingAs($admin)
            ->patchJson('/api/finance/advanced/entries/supplier/'.$entryId.'/approve')
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->actingAs($finance)
            ->getJson('/api/finance/advanced/overview?from=2026-07-18&to=2026-07-18')
            ->assertOk()
            ->assertJsonPath('summary.supplier_payments', 150)
            ->assertJsonPath('suppliers.0.outstanding', 250);
    }

    public function test_expense_changes_net_profit_only_after_approval_and_void_removes_it(): void
    {
        $finance = $this->user('Finance Team');
        $admin = $this->user('Admin');
        $this->booking($admin, 'PROFIT01', 500, 200, 300);

        $expense = $this->actingAs($finance)->postJson('/api/finance/advanced/expenses', [
            'expense_date' => '2026-07-18',
            'category' => 'Office',
            'description' => 'Office stationery',
            'amount' => 50,
            'payment_method' => 'Card',
            'reference' => 'EXP-001',
        ])->assertCreated()->assertJsonPath('status', 'pending');

        $expenseId = (int) $expense->json('id');

        $this->actingAs($finance)
            ->getJson('/api/finance/advanced/overview?from=2026-07-18&to=2026-07-18')
            ->assertOk()
            ->assertJsonPath('summary.gross_profit', 200)
            ->assertJsonPath('summary.approved_expenses', 0)
            ->assertJsonPath('summary.net_profit', 200);

        $this->actingAs($admin)
            ->patchJson('/api/finance/advanced/entries/expense/'.$expenseId.'/approve')
            ->assertOk();

        $this->actingAs($finance)
            ->getJson('/api/finance/advanced/overview?from=2026-07-18&to=2026-07-18')
            ->assertOk()
            ->assertJsonPath('summary.approved_expenses', 50)
            ->assertJsonPath('summary.net_profit', 150);

        $this->actingAs($admin)
            ->patchJson('/api/finance/advanced/entries/expense/'.$expenseId.'/void', ['reason' => 'Entered against the wrong period'])
            ->assertOk()
            ->assertJsonPath('status', 'voided');

        $this->actingAs($finance)
            ->getJson('/api/finance/advanced/overview?from=2026-07-18&to=2026-07-18')
            ->assertOk()
            ->assertJsonPath('summary.approved_expenses', 0)
            ->assertJsonPath('summary.net_profit', 200);

        $this->assertDatabaseHas('finance_expenses', [
            'id' => $expenseId,
            'status' => 'voided',
        ]);
    }

    public function test_duplicate_reference_amount_and_date_are_blocked(): void
    {
        $admin = $this->user('Admin');

        $payload = [
            'expense_date' => '2026-07-18',
            'category' => 'Software',
            'description' => 'CRM service',
            'amount' => 99.99,
            'payment_method' => 'Card',
            'reference' => 'DUPLICATE-001',
        ];

        $this->actingAs($admin)->postJson('/api/finance/advanced/expenses', $payload)->assertCreated();
        $this->actingAs($admin)->postJson('/api/finance/advanced/expenses', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'A matching finance entry with this reference, amount and date already exists.');

        $this->assertDatabaseCount('finance_expenses', 1);
    }

    public function test_agent_cannot_access_or_write_finance_ledgers(): void
    {
        $agent = $this->user('Agent');

        $this->actingAs($agent)
            ->getJson('/api/finance/advanced/overview?from=2026-07-18&to=2026-07-18')
            ->assertForbidden();

        $this->actingAs($agent)
            ->postJson('/api/finance/advanced/expenses', [
                'expense_date' => '2026-07-18',
                'category' => 'Office',
                'description' => 'Unauthorized expense',
                'amount' => 10,
                'payment_method' => 'Cash',
            ])
            ->assertForbidden();
    }

    public function test_excel_compatible_csv_export_neutralizes_formula_cells(): void
    {
        $admin = $this->user('Admin');

        $this->actingAs($admin)->postJson('/api/finance/advanced/suppliers', [
            'name' => '=HYPERLINK("https://example.invalid")',
            'opening_balance' => 20,
        ])->assertCreated();

        $response = $this->actingAs($admin)
            ->get('/api/finance/advanced/export?dataset=suppliers&from=2026-07-01&to=2026-07-18')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $content = $response->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $content);
        $this->assertStringNotContainsString("\n=HYPERLINK", $content);
    }

    public function test_finance_pages_load_the_advanced_ledger_script_without_rebuilding_react(): void
    {
        $finance = $this->user('Finance Team');

        $this->actingAs($finance)
            ->get('/finance/dashboard')
            ->assertOk()
            ->assertSee('/js/finance-ledger-suite-v1.js?v=20261009-v71b3', false);
    }

    private function user(string $role, ?string $name = null): User
    {
        return User::factory()->create([
            'name' => $name ?: $role.' User',
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function booking(User $user, string $pnr, float $salePrice, float $supplierPayable, float $ticketCost): int
    {
        return (int) $this->actingAs($user)
            ->postJson('/api/crm/bookings', [
                'booking_date' => '2026-07-18',
                'agent_name' => $user->name,
                'booking_brand' => 'RR Travels',
                'services' => 'Flight',
                'customer_name' => 'Finance Customer '.$pnr,
                'customer_email' => strtolower($pnr).'@example.com',
                'customer_phone' => '+447700900111',
                'source' => 'Friend',
                'paying_by' => 'Self',
                'due_date' => '2026-07-25',
                'flight_supplier' => 'Brightsun Travels',
                'departure_airport' => 'London Heathrow',
                'destination_airport' => 'Dubai International',
                'via' => 'Direct',
                'flight_type' => 'Return',
                'departure_date' => '2026-08-10',
                'return_date' => '2026-08-20',
                'cabin_class' => 'Economy',
                'airline' => 'Emirates',
                'pnr' => $pnr,
                'gds' => 'Amadeus',
                'pnr_expiry' => '2026-07-22',
                'fare_expiry' => '2026-07-22',
                'ticket_cost' => $ticketCost,
                'supplier_payable' => $supplierPayable,
                'basic_cost' => 0,
                'tax_cost' => 0,
                'apc_cost' => 0,
                'safi_cost' => 0,
                'bank_fee' => 0,
                'card_fee' => 0,
                'apc_payable' => 0,
                'misc_fee' => 0,
                'sale_price' => $salePrice,
                'passenger_title' => 'Mr',
                'passenger_first_name' => 'Finance',
                'passenger_surname' => 'Customer',
                'passenger_type' => 'Adult',
                'passenger_flight_total' => $salePrice,
                'passenger_total' => $salePrice,
                'payment_rows' => [],
            ])
            ->assertCreated()
            ->json('id');
    }
}
