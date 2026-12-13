<?php

namespace Tests\Feature;

use Tests\TestCase;

class LeadControlCardsV4Test extends TestCase
{
    public function test_lead_control_uses_real_responsive_cards_and_preserves_every_action(): void
    {
        $frontend = file_get_contents(resource_path('js/app.jsx'));
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('lead-control-v4-list', $frontend);
        $this->assertStringContainsString('lead-control-v4-card', $frontend);
        $this->assertStringContainsString('inquiry-control-page--lead-cards-v4', $frontend);
        $this->assertStringNotContainsString('const renderInquiryTable =', $frontend);

        foreach ([
            'Open Lead',
            'Open WhatsApp',
            'Start WhatsApp',
            'Copy Number',
            'Add Note',
            'Follow-up',
            'Close',
            'Convert to Booking',
            'assigned_agent_id',
            'inquiry_status',
            'lead.interest',
            'lead.booking_id',
        ] as $required) {
            $this->assertStringContainsString($required, $frontend);
        }

        $this->assertStringContainsString('RR_LEAD_CONTROL_CARDS_V4', $css);
        $this->assertStringContainsString('grid-template-columns: repeat(auto-fit, minmax(125px, 1fr))', $css);
        $this->assertStringContainsString('lead-control-v4-convert', $css);
        $this->assertStringContainsString('overflow-x: clip', $css);
    }
}
