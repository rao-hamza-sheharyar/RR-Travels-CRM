<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleBasedAccessControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_is_blocked_from_restricted_direct_urls(): void
    {
        $agent = $this->activeUser('Agent');

        foreach ([
            '/auth/login-events',
            '/auth/sessions',
            '/api/rbac/matrix',
            '/api/team',
            '/api/audit-logs',
            '/api/error-logs',
            '/api/whatsapp/diagnostics',
            '/api/whatsapp/embedded-signup/config',
            '/api/finance/dashboard',
            '/api/finance/bookings',
            '/api/finance/accounts',
        ] as $url) {
            $this->actingAs($agent)->getJson($url)->assertForbidden();
        }

        $this->actingAs($agent)->deleteJson('/auth/sessions')->assertForbidden();
        $this->actingAs($agent)->postJson('/api/whatsapp/connections/diagnostics', [])->assertForbidden();
        $this->actingAs($agent)->postJson('/api/whatsapp/embedded-signup/callback', [])->assertForbidden();
    }

    public function test_agent_can_create_update_bookings_and_read_invoice_payment_records(): void
    {
        $agent = $this->activeUser('Agent');

        $this->actingAs($agent)->getJson('/api/crm/overview')->assertOk();
        $this->actingAs($agent)->getJson('/api/crm/leads')->assertOk();
        $this->actingAs($agent)->getJson('/api/crm/customers')->assertOk();
        $this->actingAs($agent)->getJson('/api/crm/bookings')->assertOk();
        $this->actingAs($agent)->getJson('/api/crm/payments')->assertOk();

        $bookingResponse = $this->actingAs($agent)->postJson('/api/crm/bookings', [
            'booking_date' => now()->toDateString(),
            'agent_name' => $agent->name,
            'booking_brand' => 'RR Travels',
            'services' => 'Flight',
            'customer_name' => 'Agent Booking Customer',
            'customer_email' => 'agent.customer@example.com',
            'customer_phone' => '+447700900321',
            'source' => 'Website',
            'paying_by' => 'Self',
            'receipt_mode' => 'Bank Transfer',
            'due_date' => now()->addWeeks(2)->toDateString(),
            'flight_supplier' => 'Brightsun Travels',
            'departure_date' => now()->addMonth()->toDateString(),
            'return_date' => now()->addMonth()->addWeek()->toDateString(),
            'departure_airport' => 'London Heathrow',
            'destination_airport' => 'Dubai',
            'via' => 'Direct',
            'flight_type' => 'Return',
            'cabin_class' => 'Economy',
            'airline' => 'Emirates',
            'pnr' => 'AGT123',
            'gds' => 'Amadeus',
            'pnr_expiry' => now()->addWeek()->toDateString(),
            'fare_expiry' => now()->addWeek()->toDateString(),
            'basic_cost' => 300,
            'tax_cost' => 100,
            'apc_cost' => 0,
            'safi_cost' => 0,
            'bank_fee' => 0,
            'card_fee' => 0,
            'apc_payable' => 0,
            'misc_fee' => 0,
            'passenger_title' => 'Mr',
            'passenger_first_name' => 'Agent',
            'passenger_surname' => 'Customer',
            'passenger_type' => 'Adult',
            'passenger_flight_total' => 400,
            'passenger_hotel_total' => 0,
            'passenger_cab_total' => 0,
            'passenger_fee' => 0,
        ]);

        $bookingResponse->assertCreated()
            ->assertJsonPath('customer_name', 'Agent Booking Customer');

        $this->assertStringStartsWith('RR-', (string) $bookingResponse->json('booking_no'));

        $bookingId = $bookingResponse->json('id');
        $bookingNo = $bookingResponse->json('booking_no');
        $this->assertSame('RR-1001', $bookingNo);

        $this->actingAs($agent)->patchJson("/api/crm/bookings/{$bookingId}", [
            'agent_name' => 'Jenny',
            'booking_brand' => 'RR Travels',
            'customer_name' => 'Edited Booking Customer',
            'customer_phone' => '+447700900654',
            'customer_email' => 'edited.customer@example.com',
            'destination_airport' => 'Jeddah',
        ])->assertOk()
            ->assertJsonPath('id', $bookingId)
            ->assertJsonPath('booking_no', $bookingNo)
            ->assertJsonPath('customer_name', 'Edited Booking Customer')
            ->assertJsonPath('agent_name', $agent->name)
            ->assertJsonPath('destination_airport', 'Jeddah');

        $this->assertDatabaseHas('bookings', [
            'id' => $bookingId,
            'booking_no' => $bookingNo,
            'customer_name' => 'Edited Booking Customer',
            'customer_phone' => '+447700900654',
            'customer_email' => 'edited.customer@example.com',
            'agent_name' => $agent->name,
            'destination_airport' => 'Jeddah',
        ]);
        $this->assertDatabaseCount('bookings', 1);

        $this->actingAs($agent)->deleteJson("/api/crm/bookings/{$bookingId}")->assertForbidden();
        $this->actingAs($agent)->postJson('/api/crm/payments', [])->assertForbidden();
    }

    public function test_manager_has_operations_access_without_admin_monitoring_access(): void
    {
        $manager = $this->activeUser('Manager');

        $this->actingAs($manager)->getJson('/api/crm/leads')->assertOk();
        $this->actingAs($manager)->getJson('/api/crm/commissions')->assertOk();
        $this->actingAs($manager)->getJson('/api/team-performance')->assertOk();
        $this->actingAs($manager)->getJson('/api/team')->assertForbidden();
        $this->actingAs($manager)->getJson('/api/audit-logs')->assertForbidden();
        $this->actingAs($manager)->getJson('/api/whatsapp/diagnostics')->assertForbidden();
        $this->actingAs($manager)->getJson('/api/whatsapp/conversations')->assertForbidden();
        $this->actingAs($manager)->getJson('/api/whatsapp/status')->assertForbidden();
    }

    public function test_team_list_hides_inactive_and_local_test_users_by_default(): void
    {
        $superAdmin = $this->activeUser('Super Admin');
        $visible = User::factory()->create([
            'name' => 'Visible Agent',
            'email' => 'visible.agent@example.com',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
        $qaUser = User::factory()->create([
            'name' => 'QA Agent',
            'email' => 'qa.agent@rrtravels.local',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
        $inactive = User::factory()->create([
            'name' => 'Paused Agent',
            'email' => 'paused.agent@example.com',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Paused',
        ]);

        $this->actingAs($superAdmin)
            ->getJson('/api/team')
            ->assertOk()
            ->assertJsonFragment(['email' => $visible->email])
            ->assertJsonMissing(['email' => $qaUser->email])
            ->assertJsonMissing(['email' => $inactive->email]);

        $this->actingAs($superAdmin)
            ->getJson('/api/team?include_hidden_users=1')
            ->assertOk()
            ->assertJsonFragment(['email' => $qaUser->email])
            ->assertJsonFragment(['email' => $inactive->email]);
    }

    public function test_admin_can_access_control_and_monitoring_endpoints(): void
    {
        $admin = $this->activeUser('Admin');

        $this->actingAs($admin)->getJson('/api/rbac/matrix')->assertOk();
        $this->actingAs($admin)->getJson('/api/team')->assertOk();
        $this->actingAs($admin)->getJson('/api/audit-logs')->assertOk();
        $this->actingAs($admin)->getJson('/api/error-logs')->assertOk();
    }

    public function test_finance_team_has_finance_safe_access_without_lead_pipeline_or_admin_system_access(): void
    {
        $finance = $this->activeUser('Finance Team');

        $this->actingAs($finance)->getJson('/api/crm/bookings')->assertOk();
        $this->actingAs($finance)->getJson('/api/crm/payments')->assertOk();
        $this->actingAs($finance)->getJson('/api/finance/dashboard')->assertOk();
        $this->actingAs($finance)->getJson('/api/finance/bookings')->assertOk();
        $this->actingAs($finance)->getJson('/api/finance/accounts')->assertOk();
        $this->actingAs($finance)->getJson('/api/finance/suppliers')->assertOk();

        $this->actingAs($finance)->getJson('/api/crm/overview')->assertForbidden();
        $this->actingAs($finance)->getJson('/api/crm/leads')->assertForbidden();
        $this->actingAs($finance)->getJson('/api/inquiries')->assertForbidden();
        $this->actingAs($finance)->getJson('/api/team')->assertForbidden();
        $this->actingAs($finance)->getJson('/api/audit-logs')->assertForbidden();
        $this->actingAs($finance)->getJson('/api/rbac/matrix')->assertForbidden();
    }

    public function test_admin_can_create_finance_team_user(): void
    {
        $admin = $this->activeUser('Admin');

        $this->actingAs($admin)->postJson('/api/team', [
            'name' => 'Finance Panel User',
            'email' => 'finance.panel@example.com',
            'password' => 'StrongPassword123!',
            'role' => 'Finance Team',
            'subscription' => 'active',
            'status' => 'Active',
        ])->assertCreated()
            ->assertJsonPath('role', 'Finance Team');
    }

    public function test_finance_panel_web_routes_render_spa_entry(): void
    {
        $this->get('/finance/login')->assertRedirect('/login?scope=finance');

        foreach ([
            '/finance/dashboard',
            '/finance/pending-tasks',
            '/finance/bookings/pending',
            '/finance/bookings/issued',
            '/finance/bookings/cancelled',
            '/finance/bookings/hold',
            '/finance/bookings/search',
            '/finance/accounts',
            '/finance/reports',
            '/finance/suppliers',
        ] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('RR Travels CRM');
        }
    }

    public function test_removed_finance_lead_and_inquiry_routes_redirect_to_dashboard(): void
    {
        foreach ([
            '/finance/leads',
            '/finance/inquiries',
            '/finance/inquiries/new',
            '/finance/inquiries/picked',
            '/finance/inquiries/closed',
        ] as $url) {
            $this->get($url)->assertRedirect('/finance/dashboard');
        }
    }

    public function test_super_admin_slug_alias_retains_full_access(): void
    {
        $superAdmin = $this->activeUser('super_admin');

        $this->actingAs($superAdmin)->getJson('/api/rbac/matrix')->assertOk();
        $this->actingAs($superAdmin)->getJson('/api/team')->assertOk();
    }

    public function test_successful_admin_write_action_is_centrally_audited(): void
    {
        $admin = $this->activeUser('Admin');

        $this->actingAs($admin)->postJson('/api/team', [
            'name' => 'Restricted Test Agent',
            'email' => 'restricted-agent@example.com',
            'password' => 'StrongPassword123!',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ])->assertCreated();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'admin.action',
            'auditable_type' => 'route',
        ]);
    }

    private function activeUser(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }
}
