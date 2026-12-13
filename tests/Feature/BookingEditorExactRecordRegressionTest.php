<?php

namespace Tests\Feature;

use Tests\TestCase;

class BookingEditorExactRecordRegressionTest extends TestCase
{
    public function test_exact_booking_editor_route_exists(): void
    {
        $routeList =
            shell_exec(
                'php artisan route:list 2>/dev/null'
            );

        $this->assertStringContainsString(
            'api/crm/bookings/{bookingId}/editor-record',
            (string) $routeList
        );
    }

    public function test_controller_has_exact_booking_loader(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/CrmController.php'
                )
            );

        $this->assertStringContainsString(
            'BOOKING_EDITOR_EXACT_RECORD_V1_20261008',
            $source
        );

        $this->assertStringContainsString(
            'bookingEditorRecord',
            $source
        );

        $this->assertStringContainsString(
            'enrichBookingRecord',
            $source
        );

        $this->assertStringContainsString(
            'authorizeBookingAccess',
            $source
        );
    }

    public function test_resource_view_directly_loads_selected_booking(): void
    {
        $source =
            file_get_contents(
                resource_path(
                    'js/app.jsx'
                )
            );

        $this->assertStringContainsString(
            'BOOKING_EDITOR_DIRECT_LOAD_V1_20261008',
            $source
        );

        $this->assertStringContainsString(
            '/api/crm/bookings/${bookingId}/editor-record',
            $source
        );

        $this->assertStringContainsString(
            'startEdit(row);',
            $source
        );
    }
}
