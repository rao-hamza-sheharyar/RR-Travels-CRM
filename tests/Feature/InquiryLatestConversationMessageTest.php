<?php

namespace Tests\Feature;

use Tests\TestCase;

class InquiryLatestConversationMessageTest extends TestCase
{
    public function test_inquiry_preview_uses_latest_message_from_either_direction(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/InquiryController.php'));
        $frontend = file_get_contents(resource_path('js/app.jsx'));
        $css = file_get_contents(resource_path('css/app.css'));

        $start = strpos($controller, 'private function hydrateLatestWhatsappMessages');
        $end = strpos($controller, 'private function activityDateExpression', $start);
        $hydrator = substr($controller, $start, $end - $start);

        $this->assertStringNotContainsString("->where('direction', 'inbound')", $hydrator);
        $this->assertStringContainsString('latest_message_direction', $hydrator);
        $this->assertStringContainsString('latest_message_sender', $hydrator);
        $this->assertStringContainsString('latest_message_label', $hydrator);
        $this->assertStringContainsString('latest_message_time', $hydrator);
        $this->assertStringContainsString('WhatsApp Business App reply', $hydrator);
        $this->assertStringContainsString('Team reply', $hydrator);
        $this->assertStringContainsString("str_starts_with(\$direction, 'outbound')", $hydrator);

        $this->assertStringContainsString('Latest conversation message', $frontend);
        $this->assertStringContainsString('lead.latest_message_direction', $frontend);
        $this->assertStringContainsString('lead.latest_message_label', $frontend);
        $this->assertStringContainsString('lead.latest_message_time', $frontend);

        $this->assertStringContainsString('RR_INQUIRY_LATEST_CONVERSATION_MESSAGE_V1', $css);
        $this->assertStringContainsString('lead-control-v4-message.is-outbound', $css);
    }
}
