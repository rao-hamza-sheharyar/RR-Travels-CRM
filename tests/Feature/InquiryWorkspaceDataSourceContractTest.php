<?php

namespace Tests\Feature;

use Tests\TestCase;

class InquiryWorkspaceDataSourceContractTest extends TestCase
{
    public function test_inquiry_workspace_is_database_backed_and_has_nextgen_ui_contract(): void
    {
        $frontend = file_get_contents(resource_path('js/app.jsx'));
        $controller = file_get_contents(app_path('Http/Controllers/InquiryController.php'));
        $statsService = file_get_contents(app_path('Services/LeadControlStatsService.php'));
        $css = file_get_contents(resource_path('css/app.css'));

        $start = strpos($frontend, 'function InquiryControlView({ session, onOpen }) {');
        $end = strpos($frontend, 'const financeModuleKeys = new Set([', $start);
        $workspace = substr($frontend, $start, $end - $start);

        $this->assertStringContainsString('/api/inquiries?', $workspace);
        $this->assertStringContainsString('/api/inquiries/follow-ups?', $workspace);
        $this->assertStringNotContainsString('seedRecords', $workspace);
        $this->assertStringNotContainsString('localStorage', $workspace);

        $this->assertStringContainsString("DB::table('crm_leads')", $controller);
        $this->assertStringContainsString("'stats' => \$stats", $controller);
        $this->assertStringContainsString("DB::table('crm_leads')", $statsService);
        $this->assertStringContainsString('public function topStats', $statsService);
        $this->assertStringContainsString('RR_NEXTGEN_INQUIRIES_UI_V1', $css);
    }
}
