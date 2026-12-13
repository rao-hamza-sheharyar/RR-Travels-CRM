<?php

namespace Tests\Feature;

use Tests\TestCase;

class WhatsappWebLayoutTest extends TestCase
{
    public function test_crm_shell_loads_whatsapp_web_layout_assets_without_rebuilding_react(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('/css/whatsapp-web-layout-v1.css?v=20260723-3', false)
            ->assertSee('/js/whatsapp-web-layout-v1.js?v=20260723-3', false);
    }

    public function test_layout_reaches_the_real_viewport_bottom_and_keeps_existing_whatsapp_features(): void
    {
        $css = file_get_contents(public_path('css/whatsapp-web-layout-v1.css'));
        $script = file_get_contents(public_path('js/whatsapp-web-layout-v1.js'));

        $this->assertIsString($css);
        $this->assertIsString($script);

        $this->assertStringContainsString('.team-inbox-shell.context-closed > .customer-context-panel', $css);
        $this->assertStringContainsString('.team-inbox-shell.context-open', $css);
        $this->assertStringContainsString('.conversation-list', $css);
        $this->assertStringContainsString('.message-stack', $css);
        $this->assertStringContainsString('.reply-box', $css);
        $this->assertStringContainsString('.customer-context-panel', $css);
        $this->assertStringContainsString('.archive-message-panel', $css);
        $this->assertStringContainsString('.chat-window-actions', $css);

        $this->assertStringContainsString("document.querySelector('.team-inbox-page')", $script);
        $this->assertStringContainsString("page.querySelector('.chat-window-head')", $script);
        $this->assertStringContainsString("page.style.setProperty('position', 'fixed', 'important')", $script);
        $this->assertStringContainsString("page.style.setProperty('bottom', '0px', 'important')", $script);
        $this->assertStringContainsString('window.visualViewport', $script);
        $this->assertStringContainsString('ResizeObserver', $script);
        $this->assertStringContainsString('Assignments, AI summary, labels, media, templates, imported history and customer details remain available.', $script);
    }
}
