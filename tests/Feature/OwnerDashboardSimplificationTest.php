<?php

namespace Tests\Feature;

use App\Services\CrmOverviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerDashboardSimplificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_returns_a_real_seven_day_performance_trend(): void
    {
        $summary = app(CrmOverviewService::class)->summary(['period' => 'today']);

        $this->assertArrayHasKey('performance_trend', $summary);
        $this->assertCount(7, $summary['performance_trend']);

        foreach ($summary['performance_trend'] as $day) {
            $this->assertSame(
                ['date', 'label', 'leads', 'bookings', 'revenue'],
                array_keys($day)
            );
            $this->assertIsInt($day['leads']);
            $this->assertIsInt($day['bookings']);
            $this->assertIsFloat($day['revenue']);
        }
    }
}
