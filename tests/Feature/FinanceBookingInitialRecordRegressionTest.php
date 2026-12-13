<?php

namespace Tests\Feature;

use Tests\TestCase;

class FinanceBookingInitialRecordRegressionTest extends TestCase
{
    public function test_resource_view_releases_stale_initial_record_guard_on_reset(): void
    {
        $source = file_get_contents(
            resource_path('js/app.jsx')
        );

        $this->assertStringContainsString(
            'FINANCE_BOOKING_INITIAL_RECORD_RESET_V1_20261008',
            $source
        );

        $resourceStart = strrpos(
            $source,
            'function ResourceView('
        );

        $this->assertNotFalse(
            $resourceStart
        );

        $resource = substr(
            $source,
            $resourceStart
        );

        $resetPosition = strpos(
            $resource,
            'openedInitialRecord.current = null;'
        );

        $editingResetPosition = strpos(
            $resource,
            'setEditing(null);'
        );

        $this->assertNotFalse(
            $resetPosition
        );

        $this->assertNotFalse(
            $editingResetPosition
        );

        $this->assertLessThan(
            $editingResetPosition,
            $resetPosition
        );

        $this->assertStringContainsString(
            'openedInitialRecord.current === initialRecordId',
            $resource
        );

        $this->assertStringContainsString(
            'startEdit(row);',
            $resource
        );
    }
}
