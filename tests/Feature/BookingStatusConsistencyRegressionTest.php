<?php

namespace Tests\Feature;

use App\Services\BookingStatusPolicy;
use Tests\TestCase;

class BookingStatusConsistencyRegressionTest extends TestCase
{
    public function test_canonical_status_buckets_are_shared(): void
    {
        $this->assertSame(
            [
                'inquiry',
                'confirmed',
                'pending',
                'payment pending',
                'partial paid',
                'paid',
            ],
            BookingStatusPolicy::forBucket('pending')
        );

        $this->assertSame(
            [
                'ticketed',
                'issued',
                'completed',
            ],
            BookingStatusPolicy::forBucket('issued')
        );

        $this->assertSame(
            [
                'hold',
                'on hold',
            ],
            BookingStatusPolicy::forBucket('hold')
        );

        $this->assertSame(
            [
                'cancelled',
                'canceled',
            ],
            BookingStatusPolicy::forBucket('cancelled')
        );
    }

    public function test_completed_can_never_be_classified_as_pending(): void
    {
        $this->assertSame(
            'issued',
            BookingStatusPolicy::bucketForStatus(
                'Completed'
            )
        );

        $this->assertNotContains(
            'completed',
            BookingStatusPolicy::forBucket(
                'pending'
            )
        );
    }

    public function test_hold_can_never_be_classified_as_pending(): void
    {
        $this->assertSame(
            'hold',
            BookingStatusPolicy::bucketForStatus(
                'On Hold'
            )
        );

        $this->assertNotContains(
            'hold',
            BookingStatusPolicy::forBucket(
                'pending'
            )
        );
    }

    public function test_finance_search_keeps_selected_status_bucket(): void
    {
        $source = file_get_contents(
            app_path(
                'Http/Controllers/FinanceController.php'
            )
        );

        $position = strpos(
            $source,
            'BOOKING_STATUS_SHARED_POLICY_V1_20261007'
        );

        $this->assertNotFalse(
            $position
        );

        $section = substr(
            $source,
            $position,
            2200
        );

        $this->assertStringContainsString(
            'BookingStatusPolicy::forBucket',
            $section
        );

        $this->assertStringNotContainsString(
            "\$search === ''",
            $section
        );
    }

    public function test_agent_and_workflow_use_same_status_policy(): void
    {
        $crm = file_get_contents(
            app_path(
                'Http/Controllers/CrmController.php'
            )
        );

        $workflow = file_get_contents(
            app_path(
                'Http/Controllers/BookingWorkflowController.php'
            )
        );

        $this->assertStringContainsString(
            'BOOKING_STATUS_SHARED_POLICY_V1_20261007',
            $crm
        );

        $this->assertStringContainsString(
            "BookingStatusPolicy::forBucket(\n                        'issued'",
            $crm
        );

        $this->assertStringContainsString(
            'BOOKING_STATUS_WORKFLOW_POLICY_V1_20261007',
            $workflow
        );
    }

    public function test_finance_all_route_does_not_fall_back_to_pending(): void
    {
        $source = file_get_contents(
            resource_path(
                'js/app.jsx'
            )
        );

        $this->assertStringContainsString(
            'BOOKING_STATUS_FINANCE_ALL_ROUTE_V1_20261007',
            $source
        );

        $this->assertStringContainsString(
            "pathname.endsWith('/all')",
            $source
        );

        $this->assertStringContainsString(
            "return 'all';",
            $source
        );
    }
}
