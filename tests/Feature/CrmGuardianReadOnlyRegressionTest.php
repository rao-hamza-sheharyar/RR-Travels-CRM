<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CrmGuardianReadOnlyRegressionTest extends TestCase
{
    public function test_guardian_command_is_registered(): void
    {
        $this->assertArrayHasKey(
            'crm:guardian',
            Artisan::all()
        );
    }

    public function test_guardian_has_sql_read_only_guard(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Services/CrmGuardianService.php'
                )
            );

        $this->assertStringContainsString(
            'beforeExecuting',
            $source
        );

        $this->assertStringContainsString(
            'CRM Guardian blocked a non-read-only SQL statement.',
            $source
        );
    }

    public function test_guardian_service_contains_no_mutation_operations(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Services/CrmGuardianService.php'
                )
            );

        foreach (
            [
                '->insert(',
                '->insertGetId(',
                '->update(',
                '->delete(',
                '->forceDelete(',
                '->save(',
                'Storage::delete(',
                "Storage::disk('local')->delete(",
            ]
            as $forbidden
        ) {
            $this->assertStringNotContainsString(
                $forbidden,
                $source
            );
        }
    }

    public function test_guardian_contains_core_integrity_checks(): void
    {
        $source =
            file_get_contents(
                app_path(
                    'Services/CrmGuardianService.php'
                )
            );

        foreach (
            [
                'customer_name_integrity',
                'duplicate_booking_numbers',
                'booking_status_policy',
                'payment_total_integrity',
                'receipt_integrity',
                'customer_identity_links',
                'booking_file_integrity',
                'legacy_customer_name_guard',
                'finance_legacy_isolation_guard',
                'finance_status_guard',
            ]
            as $check
        ) {
            $this->assertStringContainsString(
                $check,
                $source
            );
        }
    }
}
