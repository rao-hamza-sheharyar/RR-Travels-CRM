<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReplaceHarryWithShaunAgentCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_deactivates_harry_and_creates_active_shaun_agent(): void
    {
        User::factory()->create([
            'name' => 'Harry',
            'email' => 'harry@rrtravels.co.uk',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $this->artisan('crm:replace-harry-with-shaun --force')
            ->expectsOutputToContain('Temporary password:')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'email' => 'harry@rrtravels.co.uk',
            'role' => 'Agent',
            'subscription' => 'inactive',
            'status' => 'Inactive',
        ]);

        $this->assertDatabaseHas('users', [
            'name' => 'Shaun',
            'email' => 'shaun@rrtravels.co.uk',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }
}
