<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TelnyxAgentPhonePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_phone_page_uses_official_telnyxrtc_browser_global_and_pinned_sdk(): void
    {
        $agent = User::factory()->create([
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
            'must_change_password' => false,
        ]);

        config()->set(
            'telnyx.contact_center.webrtc_sdk_url',
            'https://unpkg.com/@telnyx/webrtc@2.25.8/lib/bundle.js',
        );

        $this->actingAs($agent)
            ->get('/agent-phone')
            ->assertOk()
            ->assertSee('https://unpkg.com/@telnyx/webrtc@2.25.8/lib/bundle.js', false)
            ->assertSee("typeof window.TelnyxRTC !== 'function'", false)
            ->assertSee('new window.TelnyxRTC', false)
            ->assertDontSee('TelnyxWebRTC.TelnyxRTC', false);
    }
}
