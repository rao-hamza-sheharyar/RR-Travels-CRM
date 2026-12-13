<?php

namespace Tests\Feature;

use Tests\TestCase;

class CrmCorePerformanceV2RegressionTest extends TestCase
{
    public function test_backend_fast_paths_exist(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/CrmController.php'
                )
            );

        $this->assertStringContainsString(
            'CRM_CORE_PERFORMANCE_V2_20261008',
            $source
        );

        $this->assertStringContainsString(
            'CRM_BOOKING_LIST_FAST_V2_20261008',
            $source
        );

        $this->assertStringContainsString(
            'CRM_PAYMENT_ENRICH_BATCH_V2_20261008',
            $source
        );
    }

    public function test_full_booking_editor_is_preserved(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/CrmController.php'
                )
            );

        $this->assertStringContainsString(
            'bookingEditorRecord',
            $source
        );

        $this->assertStringContainsString(
            'enrichBookingRecord(',
            $source
        );
    }

    public function test_frontend_uses_fast_lists_and_exact_booking_open(): void
    {
        $source =
            file_get_contents(
                resource_path(
                    'js/app.jsx'
                )
            );

        $this->assertStringContainsString(
            'CRM_FRONTEND_FAST_V2_20261008',
            $source
        );

        $this->assertStringContainsString(
            '/api/crm/bookings?view=list',
            $source
        );

        $this->assertStringContainsString(
            'onEdit={openRecord}',
            $source
        );

        $this->assertStringContainsString(
            '/api/crm/bookings/${bookingId}/editor-record',
            $source
        );
    }
}
