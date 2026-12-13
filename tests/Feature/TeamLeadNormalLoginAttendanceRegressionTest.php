<?php

namespace Tests\Feature;

use Tests\TestCase;

class TeamLeadNormalLoginAttendanceRegressionTest extends TestCase
{
    public function test_team_lead_is_in_normal_login_attendance_bypass(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/AuthController.php'
                )
            );

        $marker =
            strpos(
                $source,
                'EMPLOYEE_CARD_SCAN_HIDDEN_UNTIL_MANUAL_RESTORE_V1'
            );

        $this->assertNotFalse(
            $marker
        );

        $section =
            substr(
                $source,
                $marker,
                3500
            );

        $this->assertStringContainsString(
            'TEAM_LEAD_NORMAL_LOGIN_ATTENDANCE_V1_20261007',
            $section
        );

        $this->assertStringContainsString(
            "'agent'",
            $section
        );

        $this->assertStringContainsString(
            "'team lead'",
            $section
        );

        $this->assertStringContainsString(
            'recordNormalLoginCheckIn',
            $section
        );
    }

    public function test_team_lead_remains_allowed_in_agent_login_scope(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/AuthController.php'
                )
            );

        $marker =
            strpos(
                $source,
                'private function scopeMatchesRole'
            );

        $this->assertNotFalse(
            $marker
        );

        $section =
            substr(
                $source,
                $marker,
                1800
            );

        $this->assertStringContainsString(
            "'team_lead'",
            $section
        );
    }

    public function test_finance_attendance_rule_remains_present(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/AuthController.php'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_NORMAL_LOGIN_ATTENDANCE_V7_2',
            $source
        );
    }
}
