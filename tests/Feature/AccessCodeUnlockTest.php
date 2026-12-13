<?php

namespace Tests\Feature;

use App\Models\SubscriptionAccessCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessCodeUnlockTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_access_code_unlocks_current_locked_user(): void
    {
        $user = $this->lockedUser();
        $code = 'RR-VALID-1234';
        $accessCode = $this->accessCode($code, ['max_uses' => 10]);

        $this->actingAs($user)
            ->postJson('/api/account/unlock', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('user.subscription', 'active')
            ->assertJsonPath('user.status', 'Active');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
        $this->assertDatabaseHas('subscription_access_codes', [
            'id' => $accessCode->id,
            'used_count' => 1,
        ]);
        $this->assertDatabaseHas('subscription_access_code_redemptions', [
            'subscription_access_code_id' => $accessCode->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_invalid_access_code_does_not_unlock_user(): void
    {
        $user = $this->lockedUser();
        $this->accessCode('RR-CORRECT-1234');

        $this->actingAs($user)
            ->postJson('/api/account/unlock', ['code' => 'RR-WRONG-1234'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'subscription' => 'pending',
        ]);
    }

    public function test_expired_access_code_does_not_unlock_user(): void
    {
        $user = $this->lockedUser();
        $this->accessCode('RR-EXPIRED-1234', ['expires_at' => now()->subDay()]);

        $this->actingAs($user)
            ->postJson('/api/account/unlock', ['code' => 'RR-EXPIRED-1234'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'subscription' => 'pending',
        ]);
    }

    public function test_used_access_code_does_not_unlock_user(): void
    {
        $user = $this->lockedUser();
        $this->accessCode('RR-USED-1234', ['max_uses' => 1, 'used_count' => 1]);

        $this->actingAs($user)
            ->postJson('/api/account/unlock', ['code' => 'RR-USED-1234'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'subscription' => 'pending',
        ]);
    }

    public function test_locked_screen_contains_subscription_placeholder_copy(): void
    {
        $source = file_get_contents(resource_path('js/app.jsx'));

        $this->assertStringContainsString('Buy Subscription', $source);
        $this->assertStringContainsString('Starter CRM Access', $source);
        $this->assertStringContainsString('$10', $source);
        $this->assertStringContainsString('Request Subscription', $source);
        $this->assertStringContainsString('Please contact RR Travels admin to activate your subscription.', $source);
    }

    private function lockedUser(): User
    {
        return User::factory()->create([
            'role' => 'Agent',
            'subscription' => 'pending',
            'status' => 'Active',
        ]);
    }

    private function accessCode(string $code, array $overrides = []): SubscriptionAccessCode
    {
        return SubscriptionAccessCode::query()->create(array_merge([
            'label' => 'Agent unlock',
            'code_hash' => SubscriptionAccessCode::hashCode($code),
            'max_uses' => 1,
            'used_count' => 0,
            'expires_at' => now()->addDays(30),
            'is_active' => true,
        ], $overrides));
    }
}
