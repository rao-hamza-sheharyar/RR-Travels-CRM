<?php

namespace Tests\Feature;

use Tests\TestCase;

class BookingFileUploadUiRegressionTest extends TestCase
{
    public function test_booking_file_panel_avoids_nested_forms_and_native_submission(): void
    {
        $script = file_get_contents(public_path('js/booking-files-panel-v1.js'));

        $this->assertStringContainsString('RR_BOOKING_FILES_PANEL_V2', $script);
        $this->assertStringNotContainsString('<form class="rr-bf-form"', $script);
        $this->assertStringContainsString('<div class="rr-bf-form"', $script);
        $this->assertStringContainsString('id="${uploadButtonId}" type="button"', $script);
        $this->assertStringContainsString("event.preventDefault();", $script);
        $this->assertStringContainsString("event.stopPropagation();", $script);
        $this->assertStringContainsString("return lastSection.closest('form') || lastSection;", $script);
        $this->assertStringContainsString("data.append('file', file, file.name);", $script);
        $this->assertStringContainsString("state = { ...state, uploading: false };", $script);
    }

    public function test_booking_file_panel_cache_version_is_updated(): void
    {
        $middleware = file_get_contents(app_path('Http/Middleware/InjectBookingFilesPanel.php'));

        $this->assertStringContainsString('/js/booking-files-panel-v1.js?v=20260718-2', $middleware);
    }
}
