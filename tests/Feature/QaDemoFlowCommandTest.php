<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\QaDemoFlowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class QaDemoFlowCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_qa_seed_run_and_cleanup_flow_is_isolated_to_demo_prefix(): void
    {
        User::factory()->create(['name' => 'QA Agent', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active']);

        DB::table('crm_customers')->insert([
            'name' => 'Real Customer',
            'email' => 'real@example.com',
            'phone' => '+447700900123',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('qa:seed-demo-flow', ['--force' => true])->assertExitCode(0);
        $this->assertDatabaseHas('crm_leads', ['source_record_id' => QaDemoFlowService::PREFIX.'META-1001']);
        $this->assertDatabaseHas('bookings', ['booking_no' => QaDemoFlowService::BOOKING_NO]);
        $this->assertDatabaseHas('payments', ['invoice_no' => QaDemoFlowService::INVOICE_NO]);

        $this->artisan('qa:run-demo-flow')->assertExitCode(0);

        $this->artisan('qa:cleanup-demo-flow', ['--force' => true])->assertExitCode(0);
        $this->assertDatabaseMissing('bookings', ['booking_no' => QaDemoFlowService::BOOKING_NO]);
        $this->assertDatabaseMissing('crm_leads', ['source_record_id' => QaDemoFlowService::PREFIX.'META-1001']);
        $this->assertDatabaseHas('crm_customers', ['email' => 'real@example.com']);
    }

    public function test_health_check_runs_without_modifying_data(): void
    {
        $before = DB::table('crm_leads')->count();

        Artisan::call('qa:crm-health-check');

        $this->assertSame($before, DB::table('crm_leads')->count());
        $this->assertStringContainsString('CRM QA health check', Artisan::output());
    }
}
