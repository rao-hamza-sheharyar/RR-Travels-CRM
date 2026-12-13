<?php

namespace Tests\Feature;

use Tests\TestCase;

class TelnyxGlobalPhoneShellVisibilityTest extends TestCase
{
    public function test_phone_shell_is_visible_while_live_voice_flags_remain_disabled(): void
    {
        config()->set('telnyx.enabled', false);
        config()->set('telnyx.voice_enabled', false);
        config()->set('telnyx.contact_center.enabled', false);
        config()->set('telnyx.contact_center.global_phone_enabled', true);
        config()->set('telnyx.contact_center.webrtc_sdk_url', 'https://unpkg.com/@telnyx/webrtc@2.25.8/lib/bundle.js');
        config()->set('telnyx.contact_center.webrtc_sdk_fallback_url', 'https://cdn.jsdelivr.net/npm/@telnyx/webrtc@2.25.8/lib/bundle.js');

        $response = $this->get('/');
        $content = (string) $response->getContent();

        $response->assertOk();
        $response->assertSee('/css/telnyx-global-phone.css', false);
        $response->assertSee('/js/telnyx-csrf-recovery.js', false);
        $response->assertSee('/js/telnyx-webrtc-bootstrap.js', false);
        $response->assertSee('/js/telnyx-global-phone.js', false);
        $response->assertSee('data-telnyx-sdk-primary=', false);
        $response->assertSee('data-telnyx-sdk-fallback=', false);
        $response->assertSee('unpkg.com/@telnyx/webrtc@2.25.8/lib/bundle.js', false);
        $response->assertSee('cdn.jsdelivr.net/npm/@telnyx/webrtc@2.25.8/lib/bundle.js', false);

        $this->assertLessThan(
            strpos($content, '/js/telnyx-webrtc-bootstrap.js'),
            strpos($content, '/js/telnyx-csrf-recovery.js'),
        );
    }

    public function test_csrf_recovery_retries_telnyx_requests_once_after_a_419(): void
    {
        $script = file_get_contents(public_path('js/telnyx-csrf-recovery.js'));

        $this->assertIsString($script);
        $this->assertStringContainsString("url.pathname.startsWith(telnyxApiPath)", $script);
        $this->assertStringContainsString("firstResponse.status !== 419", $script);
        $this->assertStringContainsString("meta[name=\"csrf-token\"]", $script);
        $this->assertStringContainsString("__rrCsrfRetried: true", $script);
        $this->assertStringContainsString('CRM session expired. Refresh the page and sign in again.', $script);
    }
}
