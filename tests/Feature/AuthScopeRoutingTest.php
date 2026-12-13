<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthScopeRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_account_must_use_agent_login(): void
    {
        $user = $this->userWithRole('Agent');

        $this->postJson('/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'scope' => 'crm',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertGuest();

        $this->postJson('/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'scope' => 'agent',
        ])
            ->assertOk()
            ->assertJsonPath('redirect_to', '/');
    }

    public function test_finance_account_must_use_finance_login(): void
    {
        $user = $this->userWithRole('Finance Team');

        $this->postJson('/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'scope' => 'agent',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertGuest();

        $this->postJson('/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'scope' => 'finance',
        ])
            ->assertOk()
            ->assertJsonPath('redirect_to', '/finance/dashboard');
    }

    public function test_admin_account_must_use_crm_admin_login(): void
    {
        $user = $this->userWithRole('Super Admin');

        $this->postJson('/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'scope' => 'finance',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertGuest();

        $this->postJson('/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'scope' => 'crm',
        ])
            ->assertOk()
            ->assertJsonPath('redirect_to', '/');
    }

    private function userWithRole(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'Active',
            'subscription' => 'active',
            'must_change_password' => false,
        ]);
    }
}
