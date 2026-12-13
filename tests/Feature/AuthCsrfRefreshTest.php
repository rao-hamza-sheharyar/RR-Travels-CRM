<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthCsrfRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_csrf_refresh_endpoint_returns_a_fresh_token(): void
    {
        $this->getJson('/auth/csrf')
            ->assertOk()
            ->assertJsonStructure(['csrf_token']);
    }

    public function test_logout_clears_auth_and_returns_replacement_csrf_token(): void
    {
        $user = User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $this->actingAs($user)
            ->postJson('/auth/logout')
            ->assertOk()
            ->assertJson([
                'logged_out' => true,
            ])
            ->assertJsonStructure(['csrf_token']);

        $this->assertGuest();
    }
}
