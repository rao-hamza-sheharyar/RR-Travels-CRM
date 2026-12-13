<?php

namespace Tests\Feature;

use Tests\TestCase;

class InquiryWorkspaceEaseOfUseTest extends TestCase
{
    public function test_follow_up_center_is_collapsed_and_overflow_safe_by_default(): void
    {
        $frontend = file_get_contents(resource_path('js/app.jsx'));
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('showFollowUpCommand', $frontend);
        $this->assertStringContainsString('inquiry-followups-summary', $frontend);
        $this->assertStringContainsString('inquiry-control-page--easy-v2', $frontend);
        $this->assertStringContainsString('RR_EASY_INQUIRIES_UI_V2', $css);
        $this->assertStringContainsString('overflow-x: auto !important', $css);
        $this->assertStringContainsString('display: table-row-group !important', $css);
        $this->assertStringContainsString('order: 20', $css);
    }
}
