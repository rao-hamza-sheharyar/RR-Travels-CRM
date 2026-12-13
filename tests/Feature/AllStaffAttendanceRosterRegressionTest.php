<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AttendanceLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AllStaffAttendanceRosterRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_active_roles_appear_in_attendance_roster(): void
    {
        $admin = User::factory()->create([
            'role' => 'Admin',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $superAdmin = User::factory()->create([
            'name' => 'Rao Rashid Hameed',
            'role' => 'Super Admin',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $finance = User::factory()->create([
            'name' => 'Finance Team',
            'role' => 'Finance Team',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $inactive = User::factory()->create([
            'name' => 'Inactive Person',
            'role' => 'Manager',
            'status' => 'Inactive',
            'subscription' => 'active',
        ]);

        $response =
            $this->actingAs($admin)
                ->getJson(
                    '/api/attendance/agents'
                )
                ->assertOk();

        $rows =
            collect(
                $response->json('data')
            );

        $this->assertNotNull(
            $rows->firstWhere(
                'id',
                $superAdmin->id
            )
        );

        $this->assertNotNull(
            $rows->firstWhere(
                'id',
                $finance->id
            )
        );

        $this->assertNull(
            $rows->firstWhere(
                'id',
                $inactive->id
            )
        );

        $this->assertFalse(
            (bool) $rows
                ->firstWhere(
                    'id',
                    $superAdmin->id
                )['card_manageable']
        );
    }

    public function test_successful_login_is_daily_attendance_fallback(): void
    {
        $admin = User::factory()->create([
            'role' => 'Admin',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $staff = User::factory()->create([
            'name' => 'Arfa Malik',
            'email' => 'arfa-test@rrtravels.co.uk',
            'role' => 'Super Admin',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        DB::table('login_events')->insert([
            'user_id' => $staff->id,
            'email' => $staff->email,
            'status' => 'success',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Attendance Test',
            'suspicious' => false,
            'reason' => null,
            'created_at' => '2026-10-07 10:00:00',
            'updated_at' => '2026-10-07 10:00:00',
        ]);

        $response =
            $this->actingAs($admin)
                ->getJson(
                    '/api/attendance/records'
                    .'?from=2026-10-07'
                    .'&to=2026-10-07'
                )
                ->assertOk();

        $row =
            collect(
                $response->json('data')
            )
                ->firstWhere(
                    'user_id',
                    $staff->id
                );

        $this->assertNotNull($row);

        $this->assertSame(
            'Normal Login',
            $row['verification_method']
        );
    }

    public function test_failed_login_is_not_attendance(): void
    {
        $admin = User::factory()->create([
            'role' => 'Admin',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $staff = User::factory()->create([
            'name' => 'Failed Login Staff',
            'role' => 'Manager',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        DB::table('login_events')->insert([
            'user_id' => $staff->id,
            'email' => $staff->email,
            'status' => 'failed',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Attendance Test',
            'suspicious' => false,
            'reason' => null,
            'created_at' => '2026-10-07 10:00:00',
            'updated_at' => '2026-10-07 10:00:00',
        ]);

        $response =
            $this->actingAs($admin)
                ->getJson(
                    '/api/attendance/records'
                    .'?from=2026-10-07'
                    .'&to=2026-10-07'
                )
                ->assertOk();

        $this->assertNull(
            collect(
                $response->json('data')
            )
                ->firstWhere(
                    'user_id',
                    $staff->id
                )
        );
    }

    public function test_monthly_report_uses_successful_login_fallback(): void
    {
        $staff = User::factory()->create([
            'name' => 'Rao Rashid Hameed',
            'role' => 'Super Admin',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        DB::table('login_events')->insert([
            'user_id' => $staff->id,
            'email' => $staff->email,
            'status' => 'success',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Monthly Attendance Test',
            'suspicious' => false,
            'reason' => null,
            'created_at' => '2026-10-07 10:00:00',
            'updated_at' => '2026-10-07 10:00:00',
        ]);

        $report =
            app(
                AttendanceLedgerService::class
            )->monthly(
                $staff->id,
                '2026-10'
            );

        $row =
            collect(
                $report['rows']
            )
                ->firstWhere(
                    'date',
                    '2026-10-07'
                );

        $this->assertNotNull($row);

        $this->assertNotNull(
            $row['check_in_time']
        );

        $this->assertSame(
            'Normal Login',
            $row['verification_method']
        );
    }

    public function test_frontend_separates_card_list_from_attendance_roster(): void
    {
        $source =
            file_get_contents(
                resource_path(
                    'js/app.jsx'
                )
            );

        $this->assertStringContainsString(
            'ALL_STAFF_ATTENDANCE_UI_V1_20261007',
            $source
        );

        $this->assertStringContainsString(
            'const cardAgents',
            $source
        );

        $this->assertStringContainsString(
            'agent.card_manageable',
            $source
        );

        $this->assertStringContainsString(
            '{cardAgents.map((agent) => {',
            $source
        );
    }
}
