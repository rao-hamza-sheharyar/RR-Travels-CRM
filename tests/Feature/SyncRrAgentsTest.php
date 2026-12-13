<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SyncRrAgentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_preserves_old_users_and_provisions_agents_with_password_change_required(): void
    {
        User::factory()->create(['name' => 'Harry', 'email' => 'harry@rrtravels.co.uk', 'role' => 'Agent', 'subscription' => 'active', 'status' => 'Active']);
        User::factory()->create(['name' => 'Zara', 'email' => 'zara@rrtravels.co.uk', 'role' => 'Agent', 'subscription' => 'active', 'status' => 'Active']);

        $this->artisan('crm:sync-rr-agents --force')
            ->expectsQuestion('Temporary password for Shaun', 'TestShaun123!')
            ->expectsQuestion('Temporary password for Zoya', 'TestZoya1234!')
            ->expectsQuestion('Temporary password for Arfa Malik', 'TestArfa1234!')
            ->assertSuccessful();

        foreach (['harry@rrtravels.co.uk', 'zara@rrtravels.co.uk'] as $email) {
            $this->assertDatabaseHas('users', ['email' => $email, 'status' => 'Inactive', 'subscription' => 'inactive']);
        }
        foreach (['shaun@rrtravels.co.uk', 'zoya@rrtravels.co.uk', 'arfa.malik@rrtravels.co.uk'] as $email) {
            $user = User::where('email', $email)->firstOrFail();
            $this->assertSame('Agent', $user->role);
            $this->assertTrue($user->must_change_password);
            $this->assertTrue(Hash::check(match ($email) {
                'shaun@rrtravels.co.uk' => 'TestShaun123!',
                'zoya@rrtravels.co.uk' => 'TestZoya1234!',
                default => 'TestArfa1234!',
            }, $user->password));
        }
    }

    public function test_finance_temporary_password_can_be_changed_from_finance_route(): void
    {
        $user = User::factory()->create([
            'role' => 'Finance Team',
            'subscription' => 'active',
            'status' => 'Active',
            'password' => Hash::make('TempFinance123!'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user)->get('/finance/auth/change-password')->assertOk();
        $this->actingAs($user)->postJson('/finance/auth/change-password', [
            'new_password' => 'NewFinancePass456!',
            'confirm_password' => 'NewFinancePass456!',
        ])->assertOk()
            ->assertJsonPath('user.must_change_password', false)
            ->assertJsonPath('redirect_to', '/finance/dashboard');

        $fresh = $user->fresh();
        $this->assertFalse((bool) $fresh->must_change_password);
        $this->assertNotNull($fresh->password_changed_at);
        $this->assertFalse(Hash::check('TempFinance123!', $fresh->password));
        $this->assertTrue(Hash::check('NewFinancePass456!', $fresh->password));
    }

    public function test_temporary_password_change_rejects_weak_or_mismatched_password(): void
    {
        $user = User::factory()->create([
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
            'password' => Hash::make('TempAgent123!'),
            'must_change_password' => true,
        ]);

        $this->actingAs($user)->postJson('/auth/change-password', [
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/auth/change-password', [
            'password' => 'StrongAgentPass456!',
            'password_confirmation' => 'DifferentAgentPass456!',
        ])->assertStatus(422);

        $this->assertTrue((bool) $user->fresh()->must_change_password);
    }
    public function test_temporary_password_user_is_blocked_until_password_is_changed(): void
    {
        $user = User::factory()->create([
            'role' => 'Agent', 'subscription' => 'active', 'status' => 'Active',
            'password' => Hash::make('TempPass123!'), 'must_change_password' => true,
        ]);

        $this->actingAs($user)->getJson('/api/crm/bookings')->assertStatus(423);
        $this->actingAs($user)->postJson('/auth/change-password', [
            'password' => 'NewPrivatePass456!',
            'password_confirmation' => 'NewPrivatePass456!',
        ])->assertOk()->assertJsonPath('user.must_change_password', false);
        $this->actingAs($user->fresh())->getJson('/api/crm/bookings')->assertOk();
    }
}
