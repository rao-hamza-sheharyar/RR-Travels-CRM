<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LegacyBookingAgentWorkspaceRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_can_open_legacy_booking_workspace(): void
    {
        $agent = $this->user(
            'Agent',
            'legacy-agent@example.com'
        );

        $this->actingAs($agent)
            ->get('/legacy-bookings')
            ->assertOk();
    }

    public function test_normal_super_admin_can_open_legacy_booking_workspace(): void
    {
        $admin = $this->user(
            'Super Admin',
            'legacy-superadmin@example.com'
        );

        $this->actingAs($admin)
            ->get('/legacy-bookings')
            ->assertOk();
    }

    public function test_finance_roles_cannot_open_legacy_booking_workspace(): void
    {
        foreach (
            [
                'Finance',
                'Finance Team',
            ]
            as $index => $role
        ) {
            $user = $this->user(
                $role,
                'legacy-denied-'
                    .$index
                    .'@example.com'
            );

            $this->actingAs($user)
                ->get('/legacy-bookings')
                ->assertForbidden();
        }
    }

    public function test_admin_manager_and_team_lead_can_open_legacy_workspace(): void
    {
        foreach (
            [
                'Admin',
                'Manager',
                'Team Lead',
            ]
            as $index => $role
        ) {
            $user = $this->user(
                $role,
                'legacy-allowed-'
                    .$index
                    .'@example.com'
            );

            $this->actingAs($user)
                ->get('/legacy-bookings')
                ->assertOk();
        }
    }

    public function test_awais_remains_blocked_from_legacy_workspace(): void
    {
        $awais = $this->user(
            'Super Admin',
            'mawaisk308@gmail.com'
        );

        $this->actingAs($awais)
            ->get('/legacy-bookings')
            ->assertForbidden();
    }

    public function test_frontend_has_dedicated_agent_legacy_route(): void
    {
        $source = file_get_contents(
            resource_path(
                'js/app.jsx'
            )
        );

        $this->assertStringContainsString(
            'LEGACY_BOOKING_AGENT_ROUTE_STATE_V1_20261007',
            $source
        );

        $this->assertStringContainsString(
            'LEGACY_BOOKING_AGENT_PATH_V1_20261007',
            $source
        );

        $this->assertStringContainsString(
            "return '/legacy-bookings';",
            $source
        );
    }

    public function test_legacy_customer_name_recovery_guard_cannot_silently_regress(): void
    {
        $source = file_get_contents(
            app_path(
                'Http/Controllers/LegacyBookingController.php'
            )
        );

        $this->assertStringContainsString(
            'LEGACY_DUPLICATE_CUSTOMER_NAME_RECOVERY_V1_20261007',
            $source
        );

        $this->assertStringContainsString(
            'LEGACY_DUPLICATE_CUSTOMER_NAME_RESOLVER_V1_20261007',
            $source
        );

        $this->assertStringNotContainsString(
            "\$copy['customer_name'] = 'Legacy Customer';",
            $source
        );
    }

    private function user(
        string $role,
        string $email
    ): User {
        return User::factory()->create([
            'email' => $email,
            'role' => $role,
            'status' => 'Active',
            'subscription' => 'active',
            'must_change_password' => false,
        ]);
    }
}
