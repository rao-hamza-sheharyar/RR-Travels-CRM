<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsappConnectionDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_connection_defaults_to_pending_and_inactive(): void
    {
        $connection = WhatsappConnection::create([
            'waba_id' => '144486648749797',
            'phone_number_id' => '148561325006303',
        ]);

        $this->assertSame('business_app_coexistence', $connection->connection_type);
        $this->assertSame('pending', $connection->status);
        $this->assertFalse($connection->is_active);
        $this->assertNull($connection->active_slot);
    }

    public function test_admin_can_save_diagnostic_without_activating_connection(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/connections/diagnostics', [
                'status' => 'failed',
                'is_active' => true,
                'waba_id' => '144486648749797',
                'phone_number_id' => '148561325006303',
                'business_id' => '1047361730255863',
                'phone' => '+44 20 7078 8885',
                'platform_type' => 'ON_PREMISE',
                'phone_status' => 'CONNECTED',
                'quality_rating' => 'GREEN',
                'last_error' => 'Meta did not return coexistence message sync success.',
                'raw_meta_response' => ['error' => ['message' => 'coexistence_not_enabled']],
            ])
            ->assertCreated()
            ->assertJsonPath('is_active', false)
            ->assertJsonPath('status', 'failed');

        $this->assertDatabaseHas('whatsapp_connections', [
            'waba_id' => '144486648749797',
            'phone_number_id' => '148561325006303',
            'status' => 'failed',
            'is_active' => false,
        ]);
    }

    public function test_only_one_active_connection_is_allowed_by_database(): void
    {
        WhatsappConnection::create([
            'status' => 'connected',
            'is_active' => true,
            'waba_id' => 'first',
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        WhatsappConnection::create([
            'status' => 'connected',
            'is_active' => true,
            'waba_id' => 'second',
        ]);
    }

    public function test_admin_can_view_diagnostics(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/diagnostics')
            ->assertOk()
            ->assertJsonStructure([
                'env_config' => [
                    'waba_id',
                    'phone_number_id',
                    'graph_version',
                    'send_enabled',
                    'access_token_configured',
                ],
                'active_connection',
                'latest_connections',
                'webhook',
            ]);
    }

    public function test_embedded_signup_config_exposes_safe_existing_values(): void
    {
        config([
            'services.whatsapp.meta_app_id' => '2096172524329600',
            'services.whatsapp.embedded_signup_config_id' => 'config_123',
            'services.whatsapp.embedded_signup_feature' => 'app_only_install',
            'services.whatsapp.embedded_signup_feature_type' => 'whatsapp_business_app_onboarding',
            'services.whatsapp.embedded_signup_session_info_version' => 3,
            'services.whatsapp.business_account_id' => '144486648749797',
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.expected_phone' => '+44 20 7078 8885',
            'services.whatsapp.expected_business_name' => 'Rao Rashid Hameed',
            'services.whatsapp.expected_waba_name' => 'R R Travels Limited',
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/embedded-signup/config')
            ->assertOk()
            ->assertJsonPath('app_id', '2096172524329600')
            ->assertJsonPath('config_id', 'config_123')
            ->assertJsonPath('feature', 'app_only_install')
            ->assertJsonPath('feature_type', 'whatsapp_business_app_onboarding')
            ->assertJsonPath('session_info_version', 3)
            ->assertJsonPath('existing_waba_id', '144486648749797')
            ->assertJsonPath('existing_phone_number_id', '148561325006303')
            ->assertJsonPath('existing_expected_phone', '+44 20 7078 8885')
            ->assertJsonPath('expected_business_name', 'Rao Rashid Hameed')
            ->assertJsonPath('expected_waba_name', 'R R Travels Limited');
    }

    public function test_embedded_signup_callback_with_error_does_not_activate_connection(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/embedded-signup/callback', [
                'error' => ['message' => 'User cancelled Embedded Signup'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('active_changed', false)
            ->assertJsonPath('connection.is_active', false)
            ->assertJsonPath('connection.status', 'failed');

        $this->assertDatabaseMissing('whatsapp_connections', ['is_active' => true]);
    }

    public function test_embedded_signup_callback_with_missing_ids_does_not_activate_connection(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/embedded-signup/callback', [
                'source' => 'fb_login_callback',
                'data' => ['phone' => '+44 20 7078 8885'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('active_changed', false)
            ->assertJsonPath('connection.is_active', false)
            ->assertJsonPath('connection.status', 'failed');

        $this->assertDatabaseMissing('whatsapp_connections', ['is_active' => true]);
    }

    public function test_embedded_signup_callback_with_valid_ids_saves_pending_attempt_only(): void
    {
        config([
            'services.whatsapp.business_account_id' => '144486648749797',
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.expected_phone' => '+44 20 7078 8885',
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/embedded-signup/callback', [
                'source' => 'fb_login_callback',
                'data' => [
                    'waba_id' => '144486648749797',
                    'phone_number_id' => '148561325006303',
                    'business_id' => '1047361730255863',
                    'phone' => '+44 20 7078 8885',
                    'business_name' => 'Rao Rashid Hameed',
                    'waba_name' => 'R R Travels Limited',
                    'coexistence' => true,
                    'message_sync' => true,
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('active_changed', false)
            ->assertJsonPath('connection.is_active', false)
            ->assertJsonPath('connection.status', 'pending');

        $this->assertDatabaseHas('whatsapp_connections', [
            'waba_id' => '144486648749797',
            'phone_number_id' => '148561325006303',
            'status' => 'pending',
            'is_active' => false,
        ]);
        $this->assertDatabaseMissing('whatsapp_connections', ['is_active' => true]);
    }

    public function test_embedded_signup_callback_cannot_mark_connection_active(): void
    {
        config([
            'services.whatsapp.business_account_id' => '144486648749797',
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.expected_phone' => '+44 20 7078 8885',
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/embedded-signup/callback', [
                'is_active' => true,
                'data' => [
                    'waba_id' => '144486648749797',
                    'phone_number_id' => '148561325006303',
                    'phone' => '+44 20 7078 8885',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('active_changed', false)
            ->assertJsonPath('connection.is_active', false);

        $this->assertDatabaseMissing('whatsapp_connections', ['is_active' => true]);
    }

    public function test_embedded_signup_callback_does_not_change_existing_env_config(): void
    {
        config([
            'services.whatsapp.business_account_id' => '144486648749797',
            'services.whatsapp.phone_number_id' => '148561325006303',
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/embedded-signup/callback', [
                'data' => [
                    'waba_id' => 'new_waba',
                    'phone_number_id' => 'new_phone',
                    'phone' => '+44 20 7078 8885',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('connection.is_active', false);

        $this->assertSame('144486648749797', config('services.whatsapp.business_account_id'));
        $this->assertSame('148561325006303', config('services.whatsapp.phone_number_id'));
    }

    public function test_embedded_signup_callback_rejects_wrong_business_portfolio(): void
    {
        config([
            'services.whatsapp.business_account_id' => '144486648749797',
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.expected_phone' => '+44 20 7078 8885',
            'services.whatsapp.expected_business_name' => 'Rao Rashid Hameed',
            'services.whatsapp.expected_waba_name' => 'R R Travels Limited',
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/embedded-signup/callback', [
                'data' => [
                    'waba_id' => '144486648749797',
                    'phone_number_id' => '148561325006303',
                    'phone' => '+44 20 7078 8885',
                    'business_name' => 'R R Student Consultant',
                    'waba_name' => 'R R Travels Limited',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('connection.status', 'failed')
            ->assertJsonPath('connection.is_active', false);

        $this->assertDatabaseMissing('whatsapp_connections', ['is_active' => true]);
    }

    public function test_embedded_signup_callback_rejects_new_or_wrong_waba(): void
    {
        config([
            'services.whatsapp.business_account_id' => '144486648749797',
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.expected_phone' => '+44 20 7078 8885',
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/embedded-signup/callback', [
                'data' => [
                    'waba_id' => '2411228029361459',
                    'phone_number_id' => '148561325006303',
                    'phone' => '+44 20 7078 8885',
                    'business_name' => 'Rao Rashid Hameed',
                    'waba_name' => 'New WhatsApp Business Account',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('connection.status', 'failed')
            ->assertJsonPath('connection.is_active', false);

        $this->assertDatabaseMissing('whatsapp_connections', ['is_active' => true]);
    }
}
