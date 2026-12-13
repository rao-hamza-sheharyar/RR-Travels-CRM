<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamLeadAttendanceEmployeeScopeRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_lead_appears_in_attendance_employee_list(): void
    {
        $admin = User::factory()->create([
            'role' => 'Admin',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $john = User::factory()->create([
            'name' => 'John',
            'email' => 'john@rrtravels.co.uk',
            'role' => 'Team Lead',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        User::factory()->create([
            'name' => 'Normal Agent',
            'role' => 'Agent',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $response = $this
            ->actingAs($admin)
            ->getJson('/api/attendance/agents')
            ->assertOk();

        $rows = collect(
            $response->json('data')
        );

        $row = $rows->firstWhere(
            'id',
            $john->id
        );

        $this->assertNotNull($row);

        $this->assertSame(
            'John',
            $row['name']
        );

        $this->assertSame(
            'Team Lead',
            $row['role']
        );

        $this->assertSame(
            'Team Lead',
            $row['designation']
        );
    }

    public function test_agent_behavior_remains_available(): void
    {
        $admin = User::factory()->create([
            'role' => 'Admin',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $agent = User::factory()->create([
            'name' => 'Normal Agent',
            'role' => 'Agent',
            'status' => 'Active',
            'subscription' => 'active',
        ]);

        $response = $this
            ->actingAs($admin)
            ->getJson('/api/attendance/agents')
            ->assertOk();

        $row = collect(
            $response->json('data')
        )->firstWhere(
            'id',
            $agent->id
        );

        $this->assertNotNull($row);

        $this->assertSame(
            'Agent',
            $row['designation']
        );
    }

    public function test_team_lead_scope_is_present_in_find_agent(): void
    {
        $source = file_get_contents(
            app_path(
                'Http/Controllers/AgentAttendanceController.php'
            )
        );

        $this->assertStringContainsString(
            'TEAM_LEAD_ATTENDANCE_EMPLOYEE_SCOPE_V3_20261007',
            $source
        );

        $this->assertStringContainsString(
            "'LOWER(TRIM(role)) IN (?, ?)'",
            $source
        );

        $this->assertStringContainsString(
            "'team lead'",
            $source
        );

        $this->assertStringContainsString(
            "\$role === 'team lead'",
            $source
        );
    }
}
