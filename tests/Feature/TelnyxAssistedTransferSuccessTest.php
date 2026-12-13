<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TelnyxAdvancedContactCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelnyxAssistedTransferSuccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_target_answer_rebridges_customer_and_releases_source_agent(): void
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
        config()->set('telnyx.contact_center.presence_ttl_seconds', 90);

        $source = User::factory()->create(['name' => 'Source', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active']);
        $target = User::factory()->create(['name' => 'Target', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active']);
        $now = now();
        $sourceEndpoint = DB::table('telnyx_agent_endpoints')->insertGetId([
            'user_id' => $source->id, 'endpoint_type' => 'webrtc', 'sip_uri' => 'sip:source@sip.telnyx.com',
            'telephony_credential_id' => 'source-credential', 'sip_username' => 'source', 'display_name' => 'Source',
            'priority' => 100, 'active' => true, 'status' => 'busy', 'current_session_uuid' => 'transfer-success',
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $targetEndpoint = DB::table('telnyx_agent_endpoints')->insertGetId([
            'user_id' => $target->id, 'endpoint_type' => 'webrtc', 'sip_uri' => 'sip:target@sip.telnyx.com',
            'telephony_credential_id' => 'target-credential', 'sip_username' => 'target', 'display_name' => 'Target',
            'priority' => 100, 'active' => true, 'status' => 'available', 'current_session_uuid' => null,
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('telnyx_call_sessions')->insert([
            'session_uuid' => 'transfer-success', 'direction' => 'inbound', 'status' => 'bridged',
            'agent_id' => $source->id, 'agent_endpoint_id' => $sourceEndpoint,
            'customer_call_control_id' => 'customer-leg', 'agent_call_control_id' => 'source-leg',
            'customer_phone' => '+447700900123', 'business_phone' => '+442046206160',
            'recording_requested' => false, 'staff_policy_acknowledged' => true,
            'bridged_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        Http::fake([
            'https://api.telnyx.com/v2/calls' => Http::response(['data' => [
                'call_control_id' => 'target-leg', 'call_session_id' => 'provider-transfer-success',
            ]], 200),
            'https://api.telnyx.com/v2/calls/target-leg/actions/bridge' => Http::response(['data' => ['result' => 'ok']], 200),
            'https://api.telnyx.com/v2/calls/source-leg/actions/hangup' => Http::response(['data' => ['result' => 'ok']], 200),
        ]);

        $service = app(TelnyxAdvancedContactCenterService::class);
        $transfer = $service->startAssistedTransfer('transfer-success', $source->id, $target->id, '127.0.0.1');
        $service->handleVoiceEvent('call.answered', [], [
            'call_control_id' => 'target-leg', 'direction' => 'outgoing',
        ], null, null);

        $this->assertDatabaseHas('telnyx_call_transfers', ['id' => $transfer->id, 'status' => 'completed']);
        $this->assertDatabaseHas('telnyx_call_sessions', [
            'session_uuid' => 'transfer-success', 'status' => 'bridged',
            'agent_id' => $target->id, 'agent_endpoint_id' => $targetEndpoint, 'agent_call_control_id' => 'target-leg',
        ]);
        $this->assertDatabaseHas('telnyx_agent_endpoints', ['id' => $sourceEndpoint, 'status' => 'wrap_up', 'current_session_uuid' => null]);
        $this->assertDatabaseHas('telnyx_agent_endpoints', ['id' => $targetEndpoint, 'status' => 'busy', 'current_session_uuid' => 'transfer-success']);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/target-leg/actions/bridge'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/source-leg/actions/hangup'));
    }
}
