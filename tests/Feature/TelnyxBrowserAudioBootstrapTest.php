<?php

namespace Tests\Feature;

use Tests\TestCase;

class TelnyxBrowserAudioBootstrapTest extends TestCase
{
    public function test_browser_phone_uses_one_remote_audio_element_and_echo_processing(): void
    {
        $script = file_get_contents(public_path('js/telnyx-webrtc-bootstrap.js'));

        $this->assertIsString($script);
        $this->assertStringContainsString('rr-telnyx-remote-audio', $script);
        $this->assertStringContainsString('rr-telnyx-local-audio', $script);
        $this->assertStringContainsString('client.remoteElement = remoteAudio', $script);
        $this->assertStringContainsString('client.localElement = localAudio', $script);
        $this->assertStringContainsString('echoCancellation: true', $script);
        $this->assertStringContainsString('noiseSuppression: true', $script);
        $this->assertStringContainsString('autoGainControl: true', $script);
        $this->assertStringContainsString('element.defaultMuted = muted', $script);
    }
}
