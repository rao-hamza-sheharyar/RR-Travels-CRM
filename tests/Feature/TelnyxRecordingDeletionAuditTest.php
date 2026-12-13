<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TelnyxRecordingDeletionAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_retention_purge_does_not_claim_provider_deletion_without_api_key(): void
    {
        config()->set('telnyx.api_key', null);

        $rowId = DB::table('telnyx_call_recordings')->insertGetId([
            'recording_id' => 'provider-recording-001',
            'call_control_id' => 'call-control-provider-delete-001',
            'direction' => 'outbound',
            'status' => 'stored',
            'format' => 'mp3',
            'staff_notice_acknowledged' => true,
            'notice_version' => '2026-07-22-v1',
            'retention_until' => now()->subDay(),
            'legal_hold' => false,
            'created_at' => now()->subDays(91),
            'updated_at' => now()->subDay(),
        ]);

        $this->artisan('telnyx:purge-call-recordings --limit=10')
            ->assertFailed();

        $row = DB::table('telnyx_call_recordings')->where('id', $rowId)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->provider_deleted_at);
        $this->assertNull($row->deleted_at);
        $this->assertSame('stored', $row->status);
        $this->assertStringContainsString('Telnyx API key is required', (string) $row->processing_error);
    }
}
