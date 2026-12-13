<?php

namespace Tests\Feature;

use App\Http\Controllers\LegacyBookingController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LegacyBookingAccessRestrictionTest extends TestCase
{
    use RefreshDatabase;

    public function test_archive_is_available_only_to_agent_and_normal_super_admin(): void
    {
        $agent = $this->user(
            'Agent',
            'agent@example.com'
        );

        $superAdmin = $this->user(
            'Super Admin',
            'owner@example.com'
        );

        $this->actingAs($agent)
            ->getJson('/api/legacy-bookings')
            ->assertOk();

        $this->actingAs($superAdmin)
            ->getJson('/api/legacy-bookings')
            ->assertOk();
    }

    public function test_finance_roles_are_denied(): void
    {
        foreach ([
            'Finance',
            'Finance Team',
        ] as $index => $role) {
            $user = $this->user(
                $role,
                'denied'.$index.'@example.com'
            );

            $this->actingAs($user)
                ->getJson('/api/legacy-bookings')
                ->assertForbidden();
        }
    }

    public function test_admin_manager_and_team_lead_can_access_legacy_archive(): void
    {
        foreach ([
            'Admin',
            'Manager',
            'Team Lead',
        ] as $index => $role) {
            $user = $this->user(
                $role,
                'allowed'.$index.'@example.com'
            );

            $this->actingAs($user)
                ->getJson('/api/legacy-bookings')
                ->assertOk();
        }
    }

    public function test_awais_is_denied_even_as_super_admin(): void
    {
        $awais = $this->user(
            'Super Admin',
            'mawaisk308@gmail.com'
        );

        $this->actingAs($awais)
            ->getJson('/api/legacy-bookings')
            ->assertForbidden();
    }

    public function test_legacy_detail_policy_matches_archive_policy(): void
    {
        $agent = $this->user(
            'Agent',
            'agent-detail@example.com'
        );

        $superAdmin = $this->user(
            'Super Admin',
            'super-detail@example.com'
        );

        $finance = $this->user(
            'Finance Team',
            'finance-detail@example.com'
        );

        $awais = $this->user(
            'Super Admin',
            'mawaisk308@gmail.com'
        );

        $this->assertLegacyDetailAllowed(
            $agent
        );

        $this->assertLegacyDetailAllowed(
            $superAdmin
        );

        $this->assertLegacyDetailDenied(
            $finance
        );

        $this->assertLegacyDetailDenied(
            $awais
        );
    }


    public function test_finance_legacy_spa_route_is_removed_from_finance_workspace(): void
    {
        $finance = $this->user(
            'Finance Team',
            'finance-route@example.com'
        );

        $this->actingAs($finance)
            ->get('/finance/records/legacy-bookings')
            ->assertRedirect('/finance/dashboard');
    }

    public function test_duplicate_route_denies_non_legacy_roles_before_archive_work(): void
    {
        foreach ([
            ['Finance', 'finance-duplicate@example.com'],
            ['Finance Team', 'finance-team-duplicate@example.com'],
            ['Super Admin', 'mawaisk308@gmail.com'],
        ] as [$role, $email]) {
            $user = $this->user(
                $role,
                $email
            );

            $this->actingAs($user)
                ->post('/legacy-bookings/100/duplicate')
                ->assertForbidden();
        }
    }


    private function assertLegacyDetailAllowed(
        User $user
    ): void {
        $controller =
            app(
                LegacyBookingController::class
            );

        $method =
            new ReflectionMethod(
                LegacyBookingController::class,
                'authorizeBooking'
            );

        $method->setAccessible(true);

        $request =
            Request::create(
                '/legacy-bookings/100/detail',
                'GET'
            );

        $request->setUserResolver(
            fn () => $user
        );

        $method->invoke(
            $controller,
            $request,
            [
                'booking_no' =>
                    'LEGACY-100',
            ]
        );

        $this->assertTrue(true);
    }

    private function assertLegacyDetailDenied(
        User $user
    ): void {
        $controller =
            app(
                LegacyBookingController::class
            );

        $method =
            new ReflectionMethod(
                LegacyBookingController::class,
                'authorizeBooking'
            );

        $method->setAccessible(true);

        $request =
            Request::create(
                '/legacy-bookings/100/detail',
                'GET'
            );

        $request->setUserResolver(
            fn () => $user
        );

        try {
            $method->invoke(
                $controller,
                $request,
                [
                    'booking_no' =>
                        'LEGACY-100',
                ]
            );

            $this->fail(
                'Expected Legacy booking access to be denied.'
            );
        } catch (HttpException $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    private function user(
        string $role,
        string $email
    ): User {
        return User::factory()->create([
            'role' => $role,
            'email' => $email,
            'subscription' => 'active',
            'status' => 'Active',
            'must_change_password' => false,
        ]);
    }
}
