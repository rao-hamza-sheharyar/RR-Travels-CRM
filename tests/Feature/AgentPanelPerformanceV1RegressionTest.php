<?php

namespace Tests\Feature;

use Tests\TestCase;

class AgentPanelPerformanceV1RegressionTest extends TestCase
{
    public function test_agent_batch_ownership_filter_is_installed(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Http/Controllers/CrmController.php'
                )
            );

        $this->assertStringContainsString(
            'AGENT_PANEL_BATCH_OWNERSHIP_V1_20261008',
            $source
        );

        $this->assertStringContainsString(
            "->whereIn(\n                        'id',\n                        \$leadIds",
            $source
        );

        $this->assertStringContainsString(
            "'assigned_agent_id'",
            $source
        );
    }

    public function test_previous_crm_fast_paths_remain_present(): void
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

        $this->assertStringContainsString(
            'CRM_BOOKING_SQL_PREFILTER_V4_20261008',
            $source
        );
    }
}
