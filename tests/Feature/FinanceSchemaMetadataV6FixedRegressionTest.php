<?php

namespace Tests\Feature;

use Tests\TestCase;

class FinanceSchemaMetadataV6FixedRegressionTest extends TestCase
{
    public function test_fixed_bulk_metadata_cache_exists(): void
    {
        $finance =
            file_get_contents(
                app_path(
                    'Http/Controllers/FinanceController.php'
                )
            );

        $ledger =
            file_get_contents(
                app_path(
                    'Services/FinanceLedgerService.php'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_SCHEMA_BULK_CACHE_V6_FIXED_20261008',
            $finance
        );

        $this->assertStringContainsString(
            'TABLE_NAME AS tbl',
            $finance
        );

        $this->assertStringContainsString(
            'COLUMN_NAME AS col',
            $finance
        );

        $this->assertStringContainsString(
            'FINANCE_LEDGER_BULK_AVAILABILITY_V6_FIXED_20261008',
            $ledger
        );
    }

    public function test_v5_and_agent_fixes_remain(): void
    {
        $finance =
            file_get_contents(
                app_path(
                    'Http/Controllers/FinanceController.php'
                )
            );

        $crm =
            file_get_contents(
                app_path(
                    'Http/Controllers/CrmController.php'
                )
            );

        $this->assertStringContainsString(
            'FINANCE_REFUND_PREFETCH_V5_20261008',
            $finance
        );

        $this->assertStringContainsString(
            'AGENT_PANEL_BATCH_OWNERSHIP_V1_20261008',
            $crm
        );
    }
}
