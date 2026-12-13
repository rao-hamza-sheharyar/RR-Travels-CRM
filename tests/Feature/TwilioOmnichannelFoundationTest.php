<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TwilioOmnichannelFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_cannot_contact_another_agents_lead(): void
    {
        $jenny = $this->user('Jenny Agent');
        $peter = $this->user('Peter Agent');
        $lead = $this->lead($jenny, ['name' => 'Jenny Lead']);

        $this->actingAs($peter)
            ->postJson("/api/leads/{$lead}/send-sms", ['body' => 'Hello'])
            ->assertForbidden();

        $this->assertDatabaseMissing('lead_communication_activities', ['lead_id' => $lead]);
    }

    public function test_disabled_sms_whatsapp_call_and_email_actions_create_simulated_activities_without_provider_calls(): void
    {
        Http::fake();
        config(['twilio_omnichannel.enabled' => false, 'twilio_omnichannel.sendgrid.enabled' => false]);

        $agent = $this->user('Jenny Agent');
        $lead = $this->lead($agent);

        $this->actingAs($agent)->postJson("/api/leads/{$lead}/send-sms", ['body' => 'SMS update'])->assertCreated();
        $this->actingAs($agent)->postJson("/api/leads/{$lead}/send-whatsapp", ['body' => 'WhatsApp update'])->assertCreated();
        $this->actingAs($agent)->postJson("/api/leads/{$lead}/call", ['note' => 'Call attempt'])->assertCreated();
        $this->actingAs($agent)->postJson("/api/leads/{$lead}/send-email", ['subject' => 'Trip update', 'body' => 'Email update'])->assertCreated();

        foreach (['sms', 'whatsapp', 'call', 'email'] as $channel) {
            $this->assertDatabaseHas('lead_communication_activities', [
                'lead_id' => $lead,
                'agent_id' => $agent->id,
                'channel' => $channel,
                'status' => 'simulated',
            ]);
        }

        Http::assertNothingSent();
    }

    public function test_twilio_message_webhook_is_deduped_and_creates_one_activity(): void
    {
        config(['twilio_omnichannel.auth_token' => 'test-token']);
        $agent = $this->user('Jenny Agent');
        $lead = $this->lead($agent, ['phone' => '+447700900001', 'normalized_phone' => '447700900001']);

        $payload = [
            'MessageSid' => 'SM_DEMO_001',
            'MessageStatus' => 'received',
            'From' => '+447700900001',
            'To' => '+441234567890',
            'Body' => 'I need flights to Banjul',
        ];
        $headers = ['X-Twilio-Signature' => $this->twilioSignature('/webhooks/twilio/messaging', $payload)];

        $this->post('/webhooks/twilio/messaging', $payload, $headers)->assertOk()->assertJson(['received' => true]);
        $this->post('/webhooks/twilio/messaging', $payload, $headers)->assertOk()->assertJson(['duplicate' => true]);

        $this->assertDatabaseCount('twilio_message_events', 1);
        $this->assertDatabaseCount('lead_communication_activities', 1);
        $this->assertDatabaseHas('lead_communication_activities', [
            'lead_id' => $lead,
            'channel' => 'sms',
            'direction' => 'inbound',
            'provider_sid' => 'SM_DEMO_001',
        ]);
    }

    public function test_invalid_twilio_signature_is_rejected(): void
    {
        config(['twilio_omnichannel.auth_token' => 'test-token']);

        $this->post('/webhooks/twilio/messaging', ['MessageSid' => 'SM_BAD', 'MessageStatus' => 'received'], ['X-Twilio-Signature' => 'bad'])
            ->assertForbidden();
    }

    public function test_invalid_sendgrid_signature_is_rejected(): void
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('Sodium is required for SendGrid signature verification.');
        }

        $keypair = sodium_crypto_sign_keypair();
        config(['twilio_omnichannel.sendgrid.event_webhook_public_key' => base64_encode(sodium_crypto_sign_publickey($keypair))]);

        $this->postJson('/webhooks/sendgrid/events', [['email' => 'demo@example.test', 'event' => 'delivered']], [
            'X-Twilio-Email-Event-Webhook-Timestamp' => (string) now()->timestamp,
            'X-Twilio-Email-Event-Webhook-Signature' => base64_encode(random_bytes(64)),
        ])->assertForbidden();
    }

    public function test_twilio_whatsapp_adds_whatsapp_prefixes_and_uses_real_provider_status(): void
    {
        config([
            'twilio_omnichannel.enabled' => true,
            'twilio_omnichannel.account_sid' => 'AC123',
            'twilio_omnichannel.auth_token' => 'token',
            'twilio_omnichannel.whatsapp_from' => '+14155550100',
            'twilio_omnichannel.messaging_service_sid' => '',
        ]);
        Http::fake(['api.twilio.com/*' => Http::response([
            'sid' => 'SM_REAL_001',
            'status' => 'accepted',
            'to' => 'whatsapp:+447700900000',
            'from' => 'whatsapp:+14155550100',
        ], 201)]);

        $agent = $this->user('Jenny Agent');
        $lead = $this->lead($agent);

        $this->actingAs($agent)->postJson("/api/leads/{$lead}/send-whatsapp", ['body' => 'Hello'])->assertCreated();

        Http::assertSent(fn ($request) => $request['To'] === 'whatsapp:+447700900000'
            && $request['From'] === 'whatsapp:+14155550100'
            && ! isset($request['MessagingServiceSid']));
        $this->assertDatabaseHas('lead_communication_activities', [
            'provider_sid' => 'SM_REAL_001',
            'status' => 'accepted',
            'recipient' => 'whatsapp:+447700900000',
        ]);
    }

    public function test_provider_failure_is_not_recorded_as_queued_or_sent(): void
    {
        config([
            'twilio_omnichannel.enabled' => true,
            'twilio_omnichannel.account_sid' => 'AC123',
            'twilio_omnichannel.auth_token' => 'token',
            'twilio_omnichannel.sms_from' => '+14155550100',
            'twilio_omnichannel.messaging_service_sid' => '',
        ]);
        Http::fake(['api.twilio.com/*' => Http::response(['message' => 'failed'], 500)]);

        $agent = $this->user('Jenny Agent');
        $lead = $this->lead($agent);

        $this->actingAs($agent)->postJson("/api/leads/{$lead}/send-sms", ['body' => 'Hello'])->assertStatus(500);
        $this->assertDatabaseMissing('lead_communication_activities', ['lead_id' => $lead, 'status' => 'queued']);
        $this->assertDatabaseMissing('lead_communication_activities', ['lead_id' => $lead, 'status' => 'sent']);
    }

    public function test_voice_call_uses_separate_twiml_and_callback_urls(): void
    {
        config([
            'twilio_omnichannel.enabled' => true,
            'twilio_omnichannel.account_sid' => 'AC123',
            'twilio_omnichannel.auth_token' => 'token',
            'twilio_omnichannel.voice_from' => '+14155550100',
            'twilio_omnichannel.voice_twiml_url' => 'https://crm.example.test/twilio/voice.xml',
            'twilio_omnichannel.status_callback_url' => 'https://crm.example.test/webhooks/twilio/voice',
        ]);
        Http::fake(['api.twilio.com/*' => Http::response([
            'sid' => 'CA_REAL_001',
            'status' => 'queued',
            'to' => '+447700900000',
            'from' => '+14155550100',
        ], 201)]);

        $agent = $this->user('Jenny Agent');
        $lead = $this->lead($agent);

        $this->actingAs($agent)->postJson("/api/leads/{$lead}/call", ['note' => 'Call'])->assertCreated();

        Http::assertSent(fn ($request) => $request['Url'] === 'https://crm.example.test/twilio/voice.xml'
            && $request['StatusCallback'] === 'https://crm.example.test/webhooks/twilio/voice');
        $this->assertDatabaseHas('lead_communication_activities', ['provider_sid' => 'CA_REAL_001', 'status' => 'queued']);
    }

    public function test_timeline_is_chronological(): void
    {
        $agent = $this->user('Jenny Agent');
        $lead = $this->lead($agent);
        DB::table('lead_communication_activities')->insert([
            $this->activity($lead, $agent->id, 'sms', 'Second', now()->addMinutes(5)),
            $this->activity($lead, $agent->id, 'whatsapp', 'First', now()),
        ]);

        $response = $this->actingAs($agent)->getJson("/api/leads/{$lead}/timeline")->assertOk();
        $timeline = $response->json('timeline');

        $this->assertSame('First', $timeline[0]['body_preview']);
        $this->assertSame('Second', $timeline[1]['body_preview']);
    }

    public function test_agent_kpis_include_first_response_time(): void
    {
        $agent = $this->user('Jenny Agent');
        $receivedAt = now()->subMinutes(18);
        $lead = $this->lead($agent, ['first_inquiry_at' => $receivedAt, 'created_at' => $receivedAt]);
        DB::table('lead_communication_activities')->insert($this->activity($lead, $agent->id, 'whatsapp', 'First reply', $receivedAt->copy()->addMinutes(12)));

        $response = $this->actingAs($agent)->getJson("/api/agents/{$agent->id}/kpis")->assertOk();

        $this->assertSame(12, $response->json('first_response_time_minutes'));
        $this->assertSame(1, $response->json('whatsapp_sent'));
    }

    public function test_agent_workspace_is_scoped_and_super_admin_can_view_all_timelines(): void
    {
        $jenny = $this->user('Jenny Agent');
        $peter = $this->user('Peter Agent');
        $superAdmin = $this->user('Super User', 'Super Admin');
        $jennyLead = $this->lead($jenny, ['name' => 'Jenny Lead']);
        $peterLead = $this->lead($peter, ['name' => 'Peter Lead']);

        $this->actingAs($jenny)->getJson('/api/agent-leads/workspace')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Jenny Lead'])
            ->assertJsonMissing(['name' => 'Peter Lead']);

        $this->actingAs($jenny)->getJson("/api/leads/{$peterLead}/timeline")->assertForbidden();

        $this->actingAs($superAdmin)->getJson('/api/agent-leads/workspace')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Jenny Lead'])
            ->assertJsonFragment(['name' => 'Peter Lead']);

        $this->actingAs($superAdmin)->getJson("/api/leads/{$peterLead}/timeline")->assertOk();
    }

    public function test_missing_production_twilio_webhook_secret_is_rejected(): void
    {
        $originalEnvironment = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        config(['twilio_omnichannel.auth_token' => '']);

        try {
            $this->post('/webhooks/twilio/messaging', ['MessageSid' => 'SM_MISSING_SECRET'])
                ->assertForbidden();
        } finally {
            app()->detectEnvironment(fn () => $originalEnvironment);
        }
    }

    public function test_missing_production_sendgrid_webhook_key_is_rejected(): void
    {
        $originalEnvironment = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        config(['twilio_omnichannel.sendgrid.event_webhook_public_key' => '']);

        try {
            $this->postJson('/webhooks/sendgrid/events', [['email' => 'demo@example.test', 'event' => 'delivered']])
                ->assertForbidden();
        } finally {
            app()->detectEnvironment(fn () => $originalEnvironment);
        }
    }
    private function twilioSignature(string $path, array $payload): string
    {
        $url = rtrim((string) config('app.url'), '/').$path;
        ksort($payload);
        $base = $url;
        foreach ($payload as $key => $value) {
            $base .= $key.(string) $value;
        }

        return base64_encode(hash_hmac('sha1', $base, (string) config('twilio_omnichannel.auth_token'), true));
    }

    private function user(string $name, string $role = 'Agent'): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function lead(User $agent, array $overrides = []): int
    {
        $now = now();

        return DB::table('crm_leads')->insertGetId(array_merge([
            'name' => 'Demo Traveller',
            'phone' => '+447700900000',
            'normalized_phone' => '447700900000',
            'email' => 'demo.traveller@example.test',
            'destination' => 'Banjul',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'inquiry_status' => 'new',
            'assigned_agent_id' => $agent->id,
            'first_inquiry_at' => $now,
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function activity(int $leadId, int $agentId, string $channel, string $body, $occurredAt): array
    {
        return [
            'lead_id' => $leadId,
            'agent_id' => $agentId,
            'channel' => $channel,
            'direction' => 'outbound',
            'provider' => $channel === 'email' ? 'sendgrid' : 'twilio',
            'provider_sid' => 'SIM-'.str()->uuid(),
            'external_event_id' => 'SIM-EVT-'.str()->uuid(),
            'status' => 'simulated',
            'body_preview' => $body,
            'metadata' => json_encode(['simulated' => true]),
            'occurred_at' => $occurredAt,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
