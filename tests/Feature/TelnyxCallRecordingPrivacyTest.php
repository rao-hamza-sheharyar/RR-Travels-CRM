<?php

namespace Tests\Feature;

use App\Jobs\DownloadTelnyxCallRecording;
use App\Models\User;
use App\Services\CallRecordingStorageService;
use App\Services\TelnyxCallRecordingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class TelnyxCallRecordingPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_setup_endpoint_exposes_voice_and_recording_webhooks(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->getJson('/api/telnyx/setup')
            ->assertOk()
            ->assertJsonPath('voice_webhook_url', 'http://localhost/webhooks/telnyx/voice')
            ->assertJsonPath('recording_webhook_url', 'http://localhost/webhooks/telnyx/recordings')
            ->assertJsonPath('customer_opt_out_digit', '9')
            ->assertJsonPath('retention_days', 90);
    }

    public function test_recorded_call_requires_staff_acknowledgement_and_creates_privacy_row(): void
    {
        $admin = $this->admin();
        $leadId = $this->lead($admin->id);
        $this->recordingConfig();

        $this->actingAs($admin)
            ->postJson('/api/leads/'.$leadId.'/recorded-call', ['note' => 'Booking confirmation'])
            ->assertStatus(422);

        Http::fake([
            'https://api.telnyx.com/v2/calls' => Http::response([
                'data' => [
                    'call_control_id' => 'call-control-privacy-001',
                    'call_leg_id' => 'call-leg-privacy-001',
                    'call_session_id' => 'call-session-privacy-001',
                ],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->postJson('/api/leads/'.$leadId.'/recorded-call', [
                'note' => 'Booking confirmation',
                'staff_notice_acknowledged' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('recording.status', 'requested')
            ->assertJsonPath('recording.staff_notice_acknowledged', 1);

        $this->assertDatabaseHas('telnyx_call_recordings', [
            'call_control_id' => 'call-control-privacy-001',
            'lead_id' => $leadId,
            'agent_id' => $admin->id,
            'staff_notice_acknowledged' => true,
            'status' => 'requested',
        ]);
        $this->assertDatabaseHas('telnyx_call_recording_audits', [
            'action' => 'staff_notice_acknowledged',
            'actor_id' => $admin->id,
        ]);
    }

    public function test_customer_can_opt_out_before_recording_starts(): void
    {
        $this->recordingConfig();
        $rowId = $this->recordingRow('call-control-opt-out');

        Http::fake([
            'https://api.telnyx.com/v2/calls/*/actions/gather_using_speak' => Http::response(['data' => ['result' => 'ok']], 200),
            'https://api.telnyx.com/v2/calls/*/actions/record_start' => Http::response(['data' => ['result' => 'ok']], 200),
        ]);

        $service = app(TelnyxCallRecordingService::class);
        $service->handleVoiceEvent('call.answered', ['id' => 'evt-answer'], [
            'call_control_id' => 'call-control-opt-out',
            'client_state' => base64_encode('{}'),
        ], null, null);

        $this->assertDatabaseHas('telnyx_call_recordings', [
            'id' => $rowId,
            'status' => 'notice_playing',
        ]);

        $service->handleVoiceEvent('call.gather.ended', ['id' => 'evt-gather'], [
            'call_control_id' => 'call-control-opt-out',
            'digits' => '9',
            'client_state' => base64_encode('{}'),
        ], null, null);

        $this->assertDatabaseHas('telnyx_call_recordings', [
            'id' => $rowId,
            'status' => 'customer_opted_out',
        ]);
        Http::assertSentCount(1);
    }

    public function test_notice_completion_without_opt_out_starts_recording(): void
    {
        $this->recordingConfig();
        $rowId = $this->recordingRow('call-control-record');

        Http::fake([
            'https://api.telnyx.com/v2/calls/*/actions/gather_using_speak' => Http::response(['data' => ['result' => 'ok']], 200),
            'https://api.telnyx.com/v2/calls/*/actions/record_start' => Http::response(['data' => ['result' => 'ok']], 200),
        ]);

        $service = app(TelnyxCallRecordingService::class);
        $service->handleVoiceEvent('call.answered', ['id' => 'evt-answer-2'], [
            'call_control_id' => 'call-control-record',
            'client_state' => base64_encode('{}'),
        ], null, null);
        $service->handleVoiceEvent('call.gather.ended', ['id' => 'evt-gather-2'], [
            'call_control_id' => 'call-control-record',
            'digits' => '',
            'status' => 'timeout',
            'client_state' => base64_encode('{}'),
        ], null, null);

        $this->assertDatabaseHas('telnyx_call_recordings', [
            'id' => $rowId,
            'status' => 'recording',
        ]);
        Http::assertSentCount(2);
    }

    public function test_recording_saved_event_is_queued_for_private_download(): void
    {
        Queue::fake();
        $this->recordingConfig();
        $rowId = $this->recordingRow('call-control-saved');

        app(TelnyxCallRecordingService::class)->handleVoiceEvent('call.recording.saved', [
            'id' => 'evt-recording-saved',
            'occurred_at' => now()->toIso8601String(),
        ], [
            'call_control_id' => 'call-control-saved',
            'call_leg_id' => 'leg-saved',
            'call_session_id' => 'session-saved',
            'recording_id' => 'recording-saved-001',
            'format' => 'mp3',
            'channels' => 'dual',
            'recording_started_at' => now()->subMinute()->toIso8601String(),
            'recording_ended_at' => now()->toIso8601String(),
        ], null, null);

        $this->assertDatabaseHas('telnyx_call_recordings', [
            'id' => $rowId,
            'recording_id' => 'recording-saved-001',
            'status' => 'recording_saved',
        ]);
        Queue::assertPushed(DownloadTelnyxCallRecording::class, fn ($job) => $job->recordingRowId === $rowId);
    }

    public function test_private_recording_container_encrypts_and_decrypts_exact_audio(): void
    {
        Storage::fake('local');
        config()->set('telnyx.recording.storage_disk', 'local');
        config()->set('telnyx.recording.encryption_key', base64_encode(random_bytes(32)));

        $audio = str_repeat('RR-TRAVELS-TEST-AUDIO-', 60000);
        $sourcePath = tempnam(sys_get_temp_dir(), 'rr-audio-');
        $this->assertIsString($sourcePath);
        file_put_contents($sourcePath, $audio);

        $relativePath = 'telnyx-call-recordings/test/roundtrip.rrrec';
        Storage::disk('local')->makeDirectory(dirname($relativePath));
        $destinationPath = Storage::disk('local')->path($relativePath);
        $service = app(CallRecordingStorageService::class);
        $method = new ReflectionMethod($service, 'encryptFile');
        $method->setAccessible(true);
        $method->invoke($service, $sourcePath, $destinationPath);
        @unlink($sourcePath);

        $encrypted = file_get_contents($destinationPath);
        $this->assertIsString($encrypted);
        $this->assertNotSame($audio, $encrypted);
        $this->assertStringNotContainsString('RR-TRAVELS-TEST-AUDIO-', $encrypted);

        ob_start();
        ob_start();
        $service->streamDecrypted((object) [
            'storage_disk' => 'local',
            'storage_path' => $relativePath,
        ]);
        ob_end_clean();
        $decrypted = ob_get_clean();

        $this->assertSame($audio, $decrypted);
    }

    public function test_legal_hold_blocks_recording_deletion(): void
    {
        $admin = $this->admin();
        $rowId = $this->recordingRow('call-control-hold', [
            'status' => 'stored',
            'legal_hold' => true,
            'legal_hold_reason' => 'Active complaint',
        ]);

        $this->actingAs($admin)
            ->deleteJson('/api/call-recordings/'.$rowId, ['reason' => 'Customer deletion request'])
            ->assertStatus(409);

        $this->assertDatabaseHas('telnyx_call_recordings', [
            'id' => $rowId,
            'deleted_at' => null,
        ]);
    }

    public function test_public_privacy_policy_discloses_call_recording_controls(): void
    {
        $this->get('/privacy-policy')
            ->assertOk()
            ->assertSee('Telephone Call Recording')
            ->assertSee('option to continue without recording')
            ->assertSee('90 days');
    }

    private function recordingConfig(): void
    {
        config()->set('telnyx.enabled', true);
        config()->set('telnyx.voice_enabled', true);
        config()->set('telnyx.recording.enabled', true);
        config()->set('telnyx.api_key', 'test-api-key');
        config()->set('telnyx.phone_number', '+442046206160');
        config()->set('telnyx.voice_connection_id', 'voice-connection-001');
        config()->set('telnyx.recording.encryption_key', base64_encode(random_bytes(32)));
        config()->set('telnyx.recording.customer_notice_enabled', true);
        config()->set('telnyx.recording.customer_opt_out_digit', '9');
        config()->set('telnyx.recording.retention_days', 90);
    }

    private function recordingRow(string $callControlId, array $overrides = []): int
    {
        $now = now();
        return DB::table('telnyx_call_recordings')->insertGetId(array_merge([
            'call_control_id' => $callControlId,
            'direction' => 'outbound',
            'status' => 'requested',
            'format' => 'mp3',
            'channels' => 'dual',
            'recording_track' => 'both',
            'staff_notice_acknowledged' => true,
            'staff_notice_acknowledged_at' => $now,
            'notice_version' => '2026-07-22-v1',
            'notice_text_sha256' => hash('sha256', 'notice'),
            'customer_opt_out_digit' => '9',
            'retention_until' => $now->copy()->addDays(90),
            'legal_hold' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function lead(int $agentId): int
    {
        return DB::table('crm_leads')->insertGetId([
            'name' => 'Recording Test Customer',
            'phone' => '+447700900123',
            'normalized_phone' => '447700900123',
            'email' => 'recording.test@example.com',
            'destination' => 'Umrah',
            'source' => 'Test',
            'stage' => 'New Lead',
            'inquiry_status' => 'New',
            'assigned_agent_id' => $agentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }
}
