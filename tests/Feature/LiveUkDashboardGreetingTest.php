<?php

namespace Tests\Feature;

use Tests\TestCase;

class LiveUkDashboardGreetingTest extends TestCase
{
    public function test_dashboard_uses_live_uk_clock_and_capitalized_dayparts(): void
    {
        $frontend = file_get_contents(
            resource_path('js/app.jsx')
        );

        $css = file_get_contents(
            resource_path('css/app.css')
        );

        $this->assertStringContainsString(
            'const [ukNow, setUkNow] = useState(() => new Date());',
            $frontend
        );

        $this->assertStringContainsString(
            'setUkNow(new Date())',
            $frontend
        );

        $this->assertStringContainsString(
            '1000',
            $frontend
        );

        $this->assertStringContainsString(
            "timeZone: 'Europe/London'",
            $frontend
        );

        foreach ([
            'Morning',
            'Afternoon',
            'Evening',
            'Night',
        ] as $period) {
            $this->assertStringContainsString(
                $period,
                $frontend
            );
        }

        $this->assertStringContainsString(
            'Good {ukGreeting}, {ownerFirstName}',
            $frontend
        );

        $this->assertStringContainsString(
            '{ukClock} UK',
            $frontend
        );

        $this->assertStringContainsString(
            'RR_LIVE_UK_DASHBOARD_GREETING_V1',
            $css
        );
    }
}
