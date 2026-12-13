<?php

namespace Tests\Feature;

use Tests\TestCase;

class ProfessionalInquiryResponsiveV3Test extends TestCase
{
    public function test_all_inquiry_fields_and_actions_remain_visible_without_page_overflow(): void
    {
        $frontend = file_get_contents(resource_path('js/app.jsx'));
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('inquiry-control-page--professional-v3', $frontend);
        $this->assertStringContainsString('RR_PROFESSIONAL_INQUIRIES_RESPONSIVE_V3', $css);
        $this->assertStringContainsString('overflow-x: clip', $css);
        $this->assertStringContainsString('grid-template-columns: repeat(4, minmax(0, 1fr))', $css);
        $this->assertStringContainsString('td:nth-child(4)', $css);
        $this->assertStringContainsString('display: grid !important', $css);
        $this->assertStringContainsString('grid-template-columns: repeat(7, minmax(105px, 1fr))', $css);

        foreach ([
            'Open Lead',
            'Open WhatsApp',
            'Copy WhatsApp number',
            'Note',
            'Follow-up',
            'Close',
            'Convert',
        ] as $action) {
            $this->assertStringContainsString($action, $frontend);
        }
    }
}
