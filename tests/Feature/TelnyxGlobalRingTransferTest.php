<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TelnyxAdvancedContactCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelnyxGlobalRingTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_available_agents_ring_and_first_answer_wins(): void
    {
        $this->config();
        $owner = $this->agent('Owner Agent');
        $other = $this->agent('Other Agent');
        $lead = $this->lead($owner->id);
        $ownerEndpoint = $this->endpoint($owner->id, 'sip:owner@sip.telnyx.com');
        $otherEndpoint = $this->endpoint($other->id, 'sip:other@sip.telnyx.com');

        Http::fake([
            'https://api.telnyx.com/v2/calls/inbound-001/actions/answer' => Http::response(['data' => ['result' => 'ok']], 200),
            'https://api.telnyx.com/v2/calls' => Http::sequence()
                ->push(['data' => ['call_control_id' => 'owner-leg', 'call_session_id' => 'provider-session']], 200)
                ->push(['data' => ['call_control_id' => 'other-leg', 'call_session_id' => 'provider-session']], 200),
            'https://api.telnyx.com/v2/calls/owner-leg/actions/bridge' => Http::response(['data' => ['result' => 'ok']], 200),
            'https://api.telnyx.com/v2/calls/other-leg/actions/hangup' => Http::response(['data' => ['result' => 'ok']], 200),
        ]);

        $service = app(TelnyxAdvancedContactCenterService::class);
        $service->handleVoiceEvent('call.initiated', [], [
            'call_control_id' => 'inbound-001',
            'call_session_id' => 'provider-session',
            'direction' => 'incoming',
            'from' => '+447700900123',
            'to' => '+442046206160',
        ], $lead, null);
        $service->handleVoiceEvent('call.answered', [], [
            'call_control_id' => 'inbound-001',
            'direction' => 'incoming',
        ], $lead, null);

        $session = DB::table('telnyx_call_sessions')->where('customer_call_control_id', 'inbound-001')->first();
        $this->assertSame(2, DB::table('telnyx_call_ring_legs')->where('session_uuid', $session->session_uuid)->count());

        $service->handleVoiceEvent('call.answered', [], [
            'call_control_id' => 'owner-leg',
            'direction' => 'outgoing',
        ], $lead, null);

        $session = DB::table('telnyx_call_sessions')->where('id', $session->id)->first();
        $this->assertSame($owner->id, (int) $session->agent_id);
        $this->assertSame('owner-leg', $session->agent_call_control_id);
        $this->assertSame('bridging', $session->status);
        $this->assertDatabaseHas('telnyx_agent_endpoints', ['id' => $ownerEndpoint, 'status' => 'busy']);
        $this->assertDatabaseHas('telnyx_agent_endpoints', ['id' => $otherEndpoint, 'status' => 'available']);
        $this->assertDatabaseHas('telnyx_call_ring_legs', ['call_control_id' => 'other-leg', 'status' => 'cancelled']);

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/owner-leg/actions/bridge'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/other-leg/actions/hangup'));
    }

    public function test_failed_assisted_transfer_keeps_original_agent_connected(): void
    {
        $this->config();
        $source = $this->agent('Source Agent');
        $target = $this->agent('Target Agent');
        $sourceEndpoint = $this->endpoint($source->id, 'sip:source@sip.telnyx.com', 'busy', 'session-transfer');
        $targetEndpoint = $this->endpoint($target->id, 'sip:target@sip.telnyx.com');

        DB::table('telnyx_call_sessions')->insert([
            'session_uuid' => 'session-transfer',
            'direction' => 'inbound',
            'status' => 'bridged',
            'agent_id' => $source->id,
            'agent_endpoint_id' => $sourceEndpoint,
            'customer_call_control_id' => 'customer-leg',
            'agent_call_control_id' => 'source-leg',
            'customer_phone' => '+447700900123',
            'business_phone' => '+442046206160',
            'bridged_at' => now(),
            'recording_requested' => false,
            'staff_policy_acknowledged' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Http::fake([
            'https://api.telnyx.com/v2/calls' => Http::response(['data' => [
                'call_control_id' => 'target-leg',
                'call_session_id' => 'provider-transfer',
            ]], 200),
        ]);

        $service = app(TelnyxAdvancedContactCenterService::class);
        $transfer = $service->startAssistedTransfer('session-transfer', $source->id, $target->id, '127.0.0.1');
        $this->assertSame('ringing', $transfer->status);

        $service->handleVoiceEvent('call.hangup', [], [
            'call_control_id' => 'target-leg',
            'hangup_cause' => 'no_answer',
            'direction' => 'outgoing',
        ], null, null);

        $this->assertDatabaseHas('telnyx_call_sessions', [
            'session_uuid' => 'session-transfer',
            'status' => 'bridged',
            'agent_id' => $source->id,
            'agent_call_control_id' => 'source-leg',
        ]);
        $this->assertDatabaseHas('telnyx_call_transfers', ['id' => $transfer->id, 'status' => 'failed']);
        $this->assertDatabaseHas('telnyx_agent_endpoints', ['id' => $sourceEndpoint, 'status' => 'busy']);
        $this->assertDatabaseHas('telnyx_agent_endpoints', ['id' => $targetEndpoint, 'status' => 'available']);
    }

    public function test_global_phone_assets_are_injected_without_rebuilding_the_react_app(): void
    {
        $this->config();
        config()->set('telnyx.contact_center.global_phone_enabled', true);

        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('/css/telnyx-global-phone.css', false);
        $response->assertSee('/js/telnyx-global-phone.js', false);
        $response->assertSee('@telnyx/webrtc@2.25.8/lib/bundle.js', false);
    }

    private function config(): void
    {
        config()->set('telnyx.enabled', true);
        config()->set('telnyx.voice_enabled', true);
        config()->set('telnyx.api_key', 'test-key');
        config()->set('telnyx.phone_number', '+442046206160');
        config()->set('telnyx.voice_connection_id', '3009696183175087408');
        config()->set('telnyx.contact_center.enabled', true);
        config()->set('telnyx.contact_center.parallel_ring_enabled', true);
        config()->set('telnyx.contact_center.record_all_calls', false);
        config()->set('telnyx.contact_center.ring_roles', ['Agent']);
        config()->set('telnyx.contact_center.ring_group_max_agents', 20);
        config()->set('telnyx.contact_center.ring_timeout_seconds', 25);
        config()->set('telnyx.contact_center.presence_ttl_seconds', 90);
        config()->set('telnyx.contact_center.webrtc_sdk_url', 'https://unpkg.com/@telnyx/webrtc@2.25.8/lib/bundle.js');
        config()->set('telnyx.recording.enabled', false);
    }

    private function agent(string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => 'Agent',
            'status' => 'Active',
            'subscription' => 'active',
        ]);
    }

    private function endpoint(int $userId, string $sipUri, string $status = 'available', ?string $sessionUuid = null): int
    {
        return DB::table('telnyx_agent_endpoints')->insertGetId([
            'user_id' => $userId,
            'endpoint_type' => 'webrtc',
            'sip_uri' => $sipUri,
            'telephony_credential_id' => 'credential-'.$userId,
            'sip_username' => 'agent-'.$userId,
            'display_name' => 'Agent '.$userId,
            'priority' => 100,
            'active' => true,
            'status' => $status,
            'current_session_uuid' => $sessionUuid,
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function lead(int $ownerId): object
    {
        $id = DB::table('crm_leads')->insertGetId([
            'name' => 'Ring Group Customer',
            'phone' => '+447700900123',
            'normalized_phone' => '447700900123',
            'email' => 'ring-group@example.com',
            'destination' => 'Umrah',
            'source' => 'Test',
            'stage' => 'New Lead',
            'inquiry_status' => 'New',
            'assigned_agent_id' => $ownerId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return DB::table('crm_leads')->where('id', $id)->first();
    }
}
