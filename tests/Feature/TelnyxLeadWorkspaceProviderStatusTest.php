<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TelnyxLeadWorkspaceProviderStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_lead_workspace_never_displays_twilio_as_the_active_provider(): void
    {
        $admin = $this->admin();

        config()->set('twilio_omnichannel.enabled', true);
        config()->set('telnyx.enabled', false);
        config()->set('telnyx.api_key', null);
        config()->set('telnyx.phone_number', '+442046206160');
        config()->set('telnyx.sms_enabled', false);
        config()->set('telnyx.whatsapp_enabled', false);
        config()->set('telnyx.voice_enabled', false);

        $response = $this->actingAs($admin)
            ->getJson('/api/agent-leads/workspace?scope=all&per_page=10');

        $response->assertOk()
            ->assertJsonPath('providers.provider', 'telnyx')
            ->assertJsonPath('providers.telnyx_enabled', false)
            ->assertJsonPath('providers.twilio_enabled', false)
            ->assertJsonPath('providers.sms_enabled', false)
            ->assertJsonPath('providers.whatsapp_enabled', false)
            ->assertJsonPath('providers.call_enabled', false)
            ->assertJsonPath(
                'providers.simulation_notice',
                'Telnyx is not connected. SMS, WhatsApp and call actions are disabled.',
            );

        $this->assertStringNotContainsString(
            'Twilio',
            (string) $response->json('providers.simulation_notice'),
        );
    }

    public function test_lead_workspace_reports_voice_only_telnyx_configuration_accurately(): void
    {
        $admin = $this->admin();

        config()->set('telnyx.enabled', true);
        config()->set('telnyx.api_key', 'test-api-key');
        config()->set('telnyx.phone_number', '+442046206160');
        config()->set('telnyx.messaging_profile_id', null);
        config()->set('telnyx.voice_connection_id', 'test-voice-connection');
        config()->set('telnyx.sms_enabled', false);
        config()->set('telnyx.whatsapp_enabled', false);
        config()->set('telnyx.voice_enabled', true);

        $this->actingAs($admin)
            ->getJson('/api/agent-leads/workspace?scope=all&per_page=10')
            ->assertOk()
            ->assertJsonPath('providers.provider', 'telnyx')
            ->assertJsonPath('providers.sms_enabled', false)
            ->assertJsonPath('providers.whatsapp_enabled', false)
            ->assertJsonPath('providers.call_enabled', true)
            ->assertJsonPath(
                'providers.simulation_notice',
                'Telnyx is connected for voice calling. SMS and WhatsApp are disabled.',
            );
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }
}
