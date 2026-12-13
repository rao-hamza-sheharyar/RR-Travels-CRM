<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TelnyxContactCenterService;
use App\Services\TelnyxVoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelnyxContactCenterArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_outbound_call_rings_agent_then_customer_and_bridges(): void
    {
        $this->contactCenterConfig();
        $agent = $this->agent();
        $lead = $this->lead($agent->id);
        $this->endpoint($agent->id, 'sip:agent-one@example.test');

        Http::fake([
            'https://api.telnyx.com/v2/calls' => Http::sequence()
                ->push(['data' => [
                    'call_control_id' => 'agent-call-control-001',
                    'call_leg_id' => 'agent-leg-001',
                    'call_session_id' => 'session-001',
                ]], 200)
                ->push(['data' => [
                    'call_control_id' => 'customer-call-control-001',
                    'call_leg_id' => 'customer-leg-001',
                    'call_session_id' => 'session-001',
                ]], 200),
            'https://api.telnyx.com/v2/calls/*/actions/bridge' => Http::response(['data' => ['result' => 'ok']], 200),
        ]);

        $activity = app(TelnyxVoiceService::class)->call($lead, $agent, 'Architecture test');
        $session = DB::table('telnyx_call_sessions')->where('activity_id', $activity->id)->first();

        $this->assertSame('agent_ringing', $session->status);
        $this->assertSame('agent-call-control-001', $session->agent_call_control_id);
        $this->assertNull($session->customer_call_control_id);

        $router = app(TelnyxContactCenterService::class);
        $router->handleVoiceEvent('call.answered', ['id' => 'evt-agent-answered'], [
            'call_control_id' => 'agent-call-control-001',
            'direction' => 'outgoing',
        ], $lead, $activity);

        $session = DB::table('telnyx_call_sessions')->where('id', $session->id)->first();
        $this->assertSame('customer_ringing', $session->status);
        $this->assertSame('customer-call-control-001', $session->customer_call_control_id);

        $router->handleVoiceEvent('call.answered', ['id' => 'evt-customer-answered'], [
            'call_control_id' => 'customer-call-control-001',
            'direction' => 'outgoing',
        ], $lead, $activity);

        $this->assertDatabaseHas('telnyx_call_sessions', [
            'id' => $session->id,
            'status' => 'bridging',
        ]);

        $router->handleVoiceEvent('call.bridged', ['id' => 'evt-bridged'], [
            'call_control_id' => 'customer-call-control-001',
        ], $lead, $activity);

        $this->assertDatabaseHas('telnyx_call_sessions', [
            'id' => $session->id,
            'status' => 'bridged',
        ]);
        $this->assertDatabaseHas('telnyx_agent_endpoints', [
            'user_id' => $agent->id,
            'status' => 'busy',
        ]);

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://api.telnyx.com/v2/calls') {
                return false;
            }
            $payload = $request->data();

            return ($payload['to'] ?? null) === 'sip:agent-one@example.test'
                && ($payload['bridge_on_answer'] ?? null) === false;
        });
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/actions/bridge'));
    }

    public function test_incoming_pstn_call_is_answered_and_routed_to_available_sip_agent(): void
    {
        $this->contactCenterConfig();
        $agent = $this->agent();
        $lead = $this->lead($agent->id);
        $this->endpoint($agent->id, 'sip:inbound-agent@example.test');

        Http::fake([
            'https://api.telnyx.com/v2/calls/inbound-call-control-001/actions/answer' => Http::response(['data' => ['result' => 'ok']], 200),
            'https://api.telnyx.com/v2/calls' => Http::response(['data' => [
                'call_control_id' => 'inbound-agent-call-001',
                'call_leg_id' => 'inbound-agent-leg-001',
                'call_session_id' => 'inbound-session-001',
            ]], 200),
        ]);

        $router = app(TelnyxContactCenterService::class);
        $router->handleVoiceEvent('call.initiated', ['id' => 'evt-inbound-initiated'], [
            'call_control_id' => 'inbound-call-control-001',
            'call_leg_id' => 'inbound-leg-001',
            'call_session_id' => 'inbound-session-001',
            'direction' => 'incoming',
            'from' => '+447700900123',
            'to' => '+442046206160',
        ], $lead, null);

        $session = DB::table('telnyx_call_sessions')
            ->where('customer_call_control_id', 'inbound-call-control-001')
            ->first();
        $this->assertNotNull($session);
        $this->assertSame('answering', $session->status);
        $this->assertSame($agent->id, (int) $session->agent_id);

        $router->handleVoiceEvent('call.answered', ['id' => 'evt-inbound-answered'], [
            'call_control_id' => 'inbound-call-control-001',
            'direction' => 'incoming',
        ], $lead, null);

        $this->assertDatabaseHas('telnyx_call_sessions', [
            'id' => $session->id,
            'agent_call_control_id' => 'inbound-agent-call-001',
            'status' => 'agent_ringing',
        ]);

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://api.telnyx.com/v2/calls') {
                return false;
            }
            $payload = $request->data();

            return ($payload['to'] ?? null) === 'sip:inbound-agent@example.test'
                && ($payload['bridge_on_answer'] ?? null) === true
                && ($payload['link_to'] ?? null) === 'inbound-call-control-001';
        });
    }

    public function test_webrtc_agent_receives_backend_generated_jwt_without_api_key_exposure(): void
    {
        $this->contactCenterConfig();
        $agent = $this->agent();
        $this->endpoint($agent->id, 'sip:gencred-agent@sip.telnyx.com', [
            'endpoint_type' => 'webrtc',
            'telephony_credential_id' => 'credential-001',
            'sip_username' => 'gencred-agent',
        ]);

        $jwt = 'eyJhbGciOiJIUzUxMiIsInR5cCI6IkpXVCJ9.eyJhdWQiOiJ0ZWxueHhfdGVsZXBob255Iiwic3ViIjoiY3JlZGVudGlhbC0wMDEifQ.c2lnbmF0dXJl';

        Http::fake([
            'https://api.telnyx.com/v2/telephony_credentials/credential-001/token' => Http::response(
                json_encode($jwt),
                201,
                ['Content-Type' => 'application/json'],
            ),
        ]);

        $this->actingAs($agent)
            ->postJson('/api/telnyx/agent-phone/token')
            ->assertOk()
            ->assertJsonPath('issued', true)
            ->assertJsonPath('token', $jwt)
            ->assertJsonMissing(['api_key']);
    }

    public function test_agent_presence_and_staff_recording_policy_are_persisted(): void
    {
        $this->contactCenterConfig();
        config()->set('telnyx.recording.enabled', true);
        config()->set('telnyx.contact_center.record_all_calls', true);
        $agent = $this->agent();
        $this->endpoint($agent->id, 'sip:policy-agent@example.test', ['status' => 'offline']);

        $this->actingAs($agent)
            ->postJson('/api/telnyx/agent-phone/recording-policy', ['accepted' => true])
            ->assertOk()
            ->assertJsonPath('acknowledged', true);

        $this->actingAs($agent)
            ->postJson('/api/telnyx/agent-phone/heartbeat', ['status' => 'available'])
            ->assertOk()
            ->assertJsonPath('endpoint.status', 'available');

        $this->assertDatabaseHas('telnyx_agent_endpoints', [
            'user_id' => $agent->id,
            'status' => 'available',
            'recording_policy_version' => '2026-07-22-v1',
        ]);
    }

    private function contactCenterConfig(): void
    {
        config()->set('telnyx.enabled', true);
        config()->set('telnyx.voice_enabled', true);
        config()->set('telnyx.api_key', 'test-api-key');
        config()->set('telnyx.phone_number', '+442046206160');
        config()->set('telnyx.voice_connection_id', '3009696183175087408');
        config()->set('telnyx.voice_webhook_url', 'https://crmrrtravels.co.uk/webhooks/telnyx/voice');
        config()->set('telnyx.contact_center.enabled', true);
        config()->set('telnyx.contact_center.record_all_calls', false);
        config()->set('telnyx.contact_center.presence_ttl_seconds', 90);
        config()->set('telnyx.recording.enabled', false);
    }

    private function agent(): User
    {
        return User::factory()->create([
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function endpoint(int $userId, string $sipUri, array $overrides = []): int
    {
        $now = now();

        return DB::table('telnyx_agent_endpoints')->insertGetId(array_merge([
            'user_id' => $userId,
            'endpoint_type' => 'sip',
            'sip_uri' => $sipUri,
            'display_name' => 'Test Agent',
            'priority' => 100,
            'active' => true,
            'status' => 'available',
            'last_seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function lead(int $agentId): object
    {
        $id = DB::table('crm_leads')->insertGetId([
            'name' => 'Contact Centre Customer',
            'phone' => '+447700900123',
            'normalized_phone' => '447700900123',
            'email' => 'contact-centre@example.com',
            'destination' => 'Umrah',
            'source' => 'Test',
            'stage' => 'New Lead',
            'inquiry_status' => 'New',
            'assigned_agent_id' => $agentId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('crm_leads')->where('id', $id)->first();
    }
}
