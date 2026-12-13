<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\ConversationSummary;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WhatsappSendPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_agent_can_send_whatsapp_reply_from_crm(): void
    {
        Carbon::setTestNow('2026-06-24 14:00:00');
        config(['services.whatsapp.send_enabled' => false]);

        $agent = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900123',
            'status' => 'Open',
            'priority' => 'Normal',
            'assigned_to' => $agent->id,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need help',
            'status' => 'received',
            'whatsapp_timestamp' => now()->subHour(),
        ]);

        $this->actingAs($agent)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['body' => 'Hello customer'])
            ->assertCreated()
            ->assertJsonPath('message.direction', 'outbound_admin')
            ->assertJsonPath('message.sent_by_name', $agent->name);
    }

    public function test_agent_can_access_inbox_but_not_whatsapp_settings_endpoints(): void
    {
        $agent = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900456',
            'status' => 'Open',
            'priority' => 'Normal',
            'assigned_to' => $agent->id,
        ]);
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.agent-block',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Blocked for agents',
            'status' => 'received',
        ]);

        ConversationSummary::create([
            'conversation_id' => $conversation->id,
            'summary' => 'Summary that agents must not access via WhatsApp monitoring.',
        ]);

        $this->actingAs($agent)
            ->getJson('/api/whatsapp/status')
            ->assertOk();

        $this->actingAs($agent)
            ->getJson('/api/whatsapp/conversations')
            ->assertOk();

        $this->actingAs($agent)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk();

        $this->actingAs($agent)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/context")
            ->assertOk();

        $this->actingAs($agent)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/summaries")
            ->assertOk();

        $this->actingAs($agent)
            ->getJson("/api/ai/travel-assistant/conversations/{$conversation->id}/summary")
            ->assertOk();

        $this->actingAs($agent)
            ->getJson('/api/whatsapp/diagnostics')
            ->assertForbidden();

        $this->actingAs($agent)
            ->getJson('/api/whatsapp/embedded-signup/config')
            ->assertForbidden();

        $this->actingAs($agent)
            ->postJson('/api/whatsapp/connections/diagnostics', [])
            ->assertForbidden();

        $this->actingAs($agent)
            ->postJson('/api/whatsapp/embedded-signup/callback', [])
            ->assertForbidden();

        $this->actingAs($agent)
            ->patchJson("/api/whatsapp/conversations/{$conversation->id}/assign", ['assigned_to' => $agent->id])
            ->assertForbidden();
    }

    public function test_conversation_list_includes_latest_message_preview(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Preview Customer',
            'phone' => '+447700900789',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Latest customer request',
            'status' => 'received',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonPath('0.last_message_preview', 'Latest customer request')
            ->assertJsonPath('0.last_message_direction', 'inbound');
    }

    public function test_opening_conversation_returns_inbound_and_outbound_admin_messages(): void
    {
        Carbon::setTestNow('2026-06-29 10:00:00');
        $agent = User::factory()->create(['name' => 'Jenny', 'role' => 'Agent', 'subscription' => 'active', 'status' => 'Active']);
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Able GOD',
            'phone' => '+447939655712',
            'normalized_phone' => '447939655712',
            'destination' => 'Flights',
            'source' => 'whatsapp',
            'assigned_agent_id' => $agent->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation = WhatsappConversation::create([
            'lead_id' => $leadId,
            'assigned_to' => $agent->id,
            'customer_name' => 'Able GOD',
            'phone' => '+447939655712',
            'status' => 'Open',
            'priority' => 'Normal',
            'last_message_at' => '2026-06-29 09:53:54',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello! I filled in your form...',
            'status' => 'received',
            'whatsapp_timestamp' => '2026-06-29 06:46:52',
            'created_at' => '2026-06-29 07:46:54',
            'updated_at' => '2026-06-29 07:46:54',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'Hi this is Jenny from RR Travels. You are looking for some flights suggest me your travel dates.',
            'status' => 'sent',
            'created_by' => $agent->id,
            'sent_by_name' => 'Jenny',
            'whatsapp_timestamp' => '2026-06-29 09:53:54',
            'created_at' => '2026-06-29 09:53:54',
            'updated_at' => '2026-06-29 09:53:54',
        ]);

        $this->actingAs($agent)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.direction', 'inbound')
            ->assertJsonPath('0.display_text', 'Hello! I filled in your form...')
            ->assertJsonPath('1.direction', 'outbound_admin')
            ->assertJsonPath('1.display_text', 'Hi this is Jenny from RR Travels. You are looking for some flights suggest me your travel dates.');
    }

    public function test_duplicate_outbound_admin_text_is_ignored_within_guard_window(): void
    {
        Carbon::setTestNow('2026-06-29 10:00:00');
        config(['services.whatsapp.send_enabled' => false]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447849410802',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Recent inbound',
            'status' => 'received',
            'whatsapp_timestamp' => now()->subMinute(),
        ]);

        $body = 'Hi this is Jenny from RR Travels. You are looking for some flights suggest me your travel dates.';

        $this->actingAs($admin)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['body' => $body])
            ->assertCreated()
            ->assertJsonMissing(['duplicate' => true]);

        $this->actingAs($admin)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['body' => $body])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertSame(1, WhatsappMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound_admin')
            ->where('body', $body)
            ->count());
    }

    public function test_conversation_context_returns_linked_customer_records(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $customerId = DB::table('crm_customers')->insertGetId([
            'name' => 'Context Customer',
            'phone' => '+447700901000',
            'email' => 'context@example.com',
            'customer_type' => 'Individual',
            'lifetime_value' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation = WhatsappConversation::create([
            'customer_id' => $customerId,
            'customer_name' => 'Context Customer',
            'phone' => '+447700901000',
            'status' => 'Open',
            'priority' => 'High',
        ]);

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/context")
            ->assertOk()
            ->assertJsonPath('customer.name', 'Context Customer')
            ->assertJsonPath('customer.email', 'context@example.com')
            ->assertJsonCount(0, 'bookings')
            ->assertJsonCount(0, 'visa_cases');
    }

    public function test_admin_can_send_whatsapp_reply_from_crm(): void
    {
        Carbon::setTestNow('2026-06-24 14:00:00');
        config(['services.whatsapp.send_enabled' => false]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900123',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need help',
            'status' => 'received',
            'whatsapp_timestamp' => now()->subHour(),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['body' => 'Hello customer'])
            ->assertCreated()
            ->assertJsonPath('message.direction', 'outbound_admin')
            ->assertJsonPath('message.sent_by_name', $admin->name);
    }

    public function test_normal_text_is_blocked_outside_24_hour_window_without_creating_failed_message(): void
    {
        Carbon::setTestNow('2026-06-24 14:00:00');
        config([
            'services.whatsapp.send_enabled' => true,
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.access_token' => 'test-token',
        ]);
        Http::fake();

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900123',
            'customer_name' => 'Jenny Smith',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Old inbound',
            'status' => 'received',
            'whatsapp_timestamp' => now()->subHours(25),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['body' => 'Hello customer'])
            ->assertStatus(422)
            ->assertJsonPath('message', '24-hour WhatsApp window closed. Use approved template message.')
            ->assertJsonPath('template_required', true);

        $this->assertSame(1, WhatsappMessage::query()->where('conversation_id', $conversation->id)->count());
        Http::assertNothingSent();
    }

    public function test_meta_131047_failure_returns_template_required_reason(): void
    {
        Carbon::setTestNow('2026-06-24 14:00:00');
        config([
            'services.whatsapp.send_enabled' => true,
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.access_token' => 'test-token',
        ]);
        Http::fake(['https://graph.facebook.com/*/148561325006303/messages' => Http::response([
            'error' => ['code' => 131047, 'message' => 'Re-engagement message required'],
        ], 400)]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900123',
            'customer_name' => 'Jenny Smith',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Recent inbound',
            'status' => 'received',
            'whatsapp_timestamp' => now()->subHour(),
        ]);

        $this->actingAs($admin)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['body' => 'Hello customer'])
            ->assertCreated()
            ->assertJsonPath('message.status', 'failed');

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('1.failure_reason', '24-hour WhatsApp window closed. Use approved template message.');
    }

    public function test_approved_template_send_path_works_with_mocked_provider(): void
    {
        config([
            'services.whatsapp.send_enabled' => true,
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.access_token' => 'test-token',
            'services.whatsapp.reengagement_template_name' => 'rr_reengagement',
            'services.whatsapp.template_language' => 'en_GB',
        ]);
        Http::fake(['https://graph.facebook.com/*/148561325006303/messages' => Http::response(['messages' => [['id' => 'wamid.template.1']]], 200)]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create(['phone' => '+447700900123', 'status' => 'Open', 'priority' => 'Normal']);

        $this->actingAs($admin)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['template_name' => 'rr_reengagement'])
            ->assertCreated()
            ->assertJsonPath('sent', true)
            ->assertJsonPath('message.status', 'sent')
            ->assertJsonPath('message.message_type', 'template')
            ->assertJsonPath('message.template_name', 'rr_reengagement')
            ->assertJsonPath('message.whatsapp_message_id', 'wamid.template.1');

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return data_get($data, 'type') === 'template'
                && data_get($data, 'template.name') === 'rr_reengagement'
                && data_get($data, 'template.language.code') === 'en_GB'
                && data_get($data, 'template.components.0.type') === 'body'
                && data_get($data, 'template.components.0.parameters.0.type') === 'text'
                && data_get($data, 'template.components.0.parameters.0.text') === 'Jenny';
        });
    }

    public function test_template_parameter_error_is_saved_as_failed_message(): void
    {
        config([
            'services.whatsapp.send_enabled' => true,
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.access_token' => 'test-token',
            'services.whatsapp.reengagement_template_name' => 'rr_travel_follow_up',
            'services.whatsapp.template_language' => 'en_GB',
        ]);
        Http::fake(['https://graph.facebook.com/*/148561325006303/messages' => Http::response([
            'error' => [
                'message' => 'Number of parameters does not match the expected number of params',
                'type' => 'OAuthException',
                'code' => 132000,
                'error_data' => [
                    'details' => 'body: number of localizable_params (0) does not match expected params (1)',
                ],
            ],
        ], 400)]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900123',
            'customer_name' => 'Robert Oduro',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);

        $this->actingAs($admin)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['template_name' => 'rr_travel_follow_up'])
            ->assertCreated()
            ->assertJsonPath('sent', false)
            ->assertJsonPath('message.status', 'failed')
            ->assertJsonPath('message.whatsapp_message_id', null)
            ->assertJsonPath('failure_reason', 'WhatsApp template parameter mismatch: body: number of localizable_params (0) does not match expected params (1)');

        $this->assertDatabaseHas('whatsapp_messages', [
            'conversation_id' => $conversation->id,
            'message_type' => 'template',
            'template_name' => 'rr_travel_follow_up',
            'status' => 'failed',
            'whatsapp_message_id' => null,
        ]);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return data_get($data, 'template.name') === 'rr_travel_follow_up'
                && data_get($data, 'template.components.0.parameters.0.text') === 'Robert';
        });
    }

    public function test_agent_cannot_send_template_to_unassigned_conversation(): void
    {
        config(['services.whatsapp.send_enabled' => false]);
        $agent = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'status' => 'Active']);
        $other = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900123',
            'status' => 'Open',
            'priority' => 'Normal',
            'assigned_to' => $other->id,
        ]);

        $this->actingAs($agent)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", ['template_name' => 'rr_reengagement'])
            ->assertForbidden();
    }

    public function test_webhook_post_payload_is_saved_even_without_message_mapping(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('received', true);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'event_type' => 'webhook_post',
            'status' => 'received',
        ]);
    }

    public function test_business_app_echo_is_saved_as_outbound_app_message(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'smb_message_echoes',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '+44 20 7078 8885',
                        ],
                        'smb_message_echoes' => [[
                            'id' => 'wamid.echo-1',
                            'from' => '+44 20 7078 8885',
                            'to' => '+44 7700 900123',
                            'type' => 'text',
                            'text' => [
                                'body' => 'Reply from WhatsApp Business App',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 1);

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.echo-1',
            'direction' => 'outbound_app',
            'body' => 'Reply from WhatsApp Business App',
            'sent_by_name' => 'WhatsApp Business App',
        ]);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'event_type' => 'message_outbound_app',
            'whatsapp_message_id' => 'wamid.echo-1',
        ]);
    }

    public function test_admin_can_open_whatsapp_image_attachment_saved_as_media_id(): void
    {
        Storage::fake('public');
        config([
            'services.whatsapp.access_token' => 'test-token',
            'services.whatsapp.graph_version' => 'v25.0',
        ]);

        Http::fake([
            'https://graph.facebook.com/v25.0/4291827207627315' => Http::response([
                'url' => 'https://lookaside.test/whatsapp-media-file',
                'mime_type' => 'image/jpeg',
            ], 200),
            'https://lookaside.test/whatsapp-media-file' => Http::response('fake-image-binary', 200, [
                'Content-Type' => 'image/jpeg',
            ]),
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900123',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.media-1',
            'direction' => 'inbound',
            'message_type' => 'image',
            'body' => 'Customer image',
            'status' => 'received',
            'customer_number' => '+447700900123',
            'media_url' => '4291827207627315',
            'payload' => [
                'message' => [
                    'image' => [
                        'id' => '4291827207627315',
                        'mime_type' => 'image/jpeg',
                    ],
                ],
            ],
        ]);

        $this->actingAs($admin)
            ->get("/api/whatsapp/messages/{$message->id}/media")
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg');

        $message->refresh();
        $this->assertNotEmpty($message->payload['media_local_path'] ?? null);
        Storage::disk('public')->assertExists($message->payload['media_local_path']);
    }

    public function test_real_like_smb_echo_messages_shape_is_saved_and_not_duplicated(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '144486648749797',
                'changes' => [[
                    'field' => 'smb_message_echoes',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '+44 20 7078 8885',
                            'phone_number_id' => '148561325006303',
                        ],
                        'contacts' => [[
                            'wa_id' => '923001234567',
                            'profile' => ['name' => 'Live Customer'],
                        ]],
                        'messages' => [[
                            'id' => 'wamid.real-smb-echo-1',
                            'from' => '923001234567',
                            'timestamp' => '1780000000',
                            'type' => 'text',
                            'text' => ['body' => 'Reply sent from mobile app'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 1);

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 0);

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.real-smb-echo-1',
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'Reply sent from mobile app',
            'customer_number' => '+923001234567',
            'sent_by_name' => 'WhatsApp Business App',
        ]);
        $this->assertSame(1, \App\Models\WhatsappMessage::query()
            ->where('whatsapp_message_id', 'wamid.real-smb-echo-1')
            ->count());
        $this->assertSame(1, \App\Models\WhatsappConversation::query()
            ->where('phone', '+923001234567')
            ->count());
    }

    public function test_existing_raw_smb_echo_can_be_backfilled_safely(): void
    {
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'smb_message_echoes',
                    'value' => [
                        'metadata' => ['display_phone_number' => '+44 20 7078 8885'],
                        'contacts' => [['wa_id' => '923009876543']],
                        'messages' => [[
                            'id' => 'wamid.backfill-echo-1',
                            'from' => '923009876543',
                            'type' => 'text',
                            'text' => ['body' => 'Old mobile reply'],
                        ]],
                    ],
                ]],
            ]],
        ];

        \App\Models\WhatsappWebhookEvent::create([
            'provider' => 'meta_direct',
            'event_type' => 'webhook_post',
            'raw_event_type' => 'smb_message_echoes',
            'status' => 'received',
            'payload' => $payload,
        ]);

        $this->artisan('whatsapp:reprocess-smb-echoes')
            ->assertSuccessful();

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.backfill-echo-1',
            'direction' => 'outbound_app',
            'body' => 'Old mobile reply',
            'customer_number' => '+923009876543',
        ]);
    }

    public function test_meta_dashboard_dummy_message_is_ignored_from_team_inbox(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '+44 20 7078 8885',
                            'phone_number_id' => '148561325006303',
                        ],
                        'contacts' => [[
                            'wa_id' => '16315551181',
                            'profile' => ['name' => 'test user name'],
                        ]],
                        'messages' => [[
                            'id' => 'wamid.meta-test-1',
                            'from' => '16315551181',
                            'type' => 'text',
                            'text' => ['body' => 'this is a text message'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 0);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'event_type' => 'webhook_post',
            'status' => 'received',
        ]);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'event_type' => 'meta_test_message',
            'whatsapp_message_id' => 'wamid.meta-test-1',
            'status' => 'ignored',
        ]);

        $this->assertDatabaseMissing('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.meta-test-1',
        ]);
    }

    public function test_latest_inbound_message_refreshes_ai_summary_with_explicit_travel_details(): void
    {
        config(['services.whatsapp.app_secret' => '']);
        config(['services.openai.api_key' => null]);

        $this->postJson('/webhooks/whatsapp', [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '+44 20 7078 8885',
                            'phone_number_id' => '148561325006303',
                        ],
                        'contacts' => [[
                            'wa_id' => '923001112233',
                            'profile' => ['name' => 'Travel Customer'],
                        ]],
                        'messages' => [[
                            'id' => 'wamid.ai-seed-1',
                            'from' => '923001112233',
                            'type' => 'text',
                            'text' => ['body' => 'Destination dubai date 10 july passengers 1 budget 200 euro'],
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $this->postJson('/webhooks/whatsapp', [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '+44 20 7078 8885',
                            'phone_number_id' => '148561325006303',
                        ],
                        'contacts' => [[
                            'wa_id' => '923001112233',
                            'profile' => ['name' => 'Travel Customer'],
                        ]],
                        'messages' => [[
                            'id' => 'wamid.ai-seed-2',
                            'from' => '923001112233',
                            'type' => 'text',
                            'text' => ['body' => 'Destination casablanca date 12 july to 26 july passengers 2 Budget 400 euro'],
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $conversation = WhatsappConversation::query()->where('phone', '+923001112233')->firstOrFail();
        $summary = ConversationSummary::query()
            ->where('conversation_id', $conversation->id)
            ->latest('generated_at')
            ->firstOrFail();

        $this->assertSame(['Casablanca'], $summary->key_points['destinations']);
        $this->assertSame(['12 July to 26 July'], $summary->key_points['travel_dates']);
        $this->assertSame(2, $summary->key_points['passenger_count']);
        $this->assertSame('400 euro', $summary->key_points['budget']);
        $this->assertStringContainsString('Casablanca', $summary->summary);
    }

    public function test_admin_can_upload_and_send_whatsapp_media(): void
    {
        Storage::fake('public');
        config([
            'services.whatsapp.send_enabled' => true,
            'services.whatsapp.phone_number_id' => '148561325006303',
            'services.whatsapp.access_token' => 'test-token',
        ]);
        Http::fake([
            'https://graph.facebook.com/*/148561325006303/media' => Http::response(['id' => '4291827207627315']),
            'https://graph.facebook.com/*/148561325006303/messages' => Http::response(['messages' => [['id' => 'wamid.outbound.media.1']]]),
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create(['phone' => '+447700900123', 'status' => 'Open', 'priority' => 'Normal']);

        $response = $this->actingAs($admin)->post(
            "/api/whatsapp/conversations/{$conversation->id}/messages",
            [
                'body' => 'Passport copy',
                'caption' => 'Passport copy',
                'media' => UploadedFile::fake()->createWithContent('passport.pdf', '%PDF-test'),
            ],
            ['Accept' => 'application/json'],
        );

        $response->assertCreated()
            ->assertJsonPath('message.message_type', 'document')
            ->assertJsonPath('message.media_id', '4291827207627315')
            ->assertJsonPath('message.whatsapp_message_id', 'wamid.outbound.media.1');

        $this->assertDatabaseHas('whatsapp_messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_admin',
            'media_id' => '4291827207627315',
            'filename' => 'passport.pdf',
        ]);
    }

    public function test_imported_history_messages_are_sorted_by_whatsapp_timestamp_then_id(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create(['phone' => '+447700900777', 'status' => 'Open', 'priority' => 'Normal']);

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.later',
            'direction' => 'inbound',
            'body' => 'Later',
            'payload' => ['source' => 'history'],
            'whatsapp_timestamp' => '2026-06-19 10:00:00',
            'created_at' => '2026-06-28 10:00:00',
            'updated_at' => '2026-06-28 10:00:00',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.earlier',
            'direction' => 'inbound',
            'body' => 'Earlier',
            'payload' => ['source' => 'history'],
            'whatsapp_timestamp' => '2026-06-19 09:00:00',
            'created_at' => '2026-06-28 10:01:00',
            'updated_at' => '2026-06-28 10:01:00',
        ]);

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('0.body', 'Earlier')
            ->assertJsonPath('1.body', 'Later');
    }

    public function test_customer_whatsapp_timestamp_orders_before_later_agent_reply_even_when_created_at_drifts(): void
    {
        config(['app.timezone' => 'Europe/London']);
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create(['phone' => '+447784493119', 'status' => 'Open', 'priority' => 'Normal']);

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.reply',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => '1',
            'status' => 'received',
            'whatsapp_timestamp' => '2026-06-27 17:14:05',
            'created_at' => '2026-06-27 18:14:06',
            'updated_at' => '2026-06-27 18:14:06',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.admin',
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'Okay, I will check it for you. Furthermore, how many passengers you are.',
            'status' => 'sent',
            'whatsapp_timestamp' => '2026-06-27 17:38:34',
            'created_at' => '2026-06-27 17:38:34',
            'updated_at' => '2026-06-27 17:38:34',
        ]);

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('0.body', 'Okay, I will check it for you. Furthermore, how many passengers you are.')
            ->assertJsonPath('0.canonical_order_at', '2026-06-27 16:38:34')
            ->assertJsonPath('1.body', '1')
            ->assertJsonPath('1.canonical_order_at', '2026-06-27 18:14:06');
    }

    public function test_live_admin_message_local_time_is_converted_to_utc_canonical_order(): void
    {
        config(['app.timezone' => 'Europe/London']);
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create(['phone' => '+447700901074', 'status' => 'Open', 'priority' => 'Normal']);

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.customer-price',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Tell price please',
            'status' => 'received',
            'whatsapp_timestamp' => '2026-07-01 14:57:22',
            'created_at' => '2026-07-01 15:57:23',
            'updated_at' => '2026-07-01 15:57:23',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.admin-one-way',
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'you want one way right ?',
            'status' => 'sent',
            'sent_at' => '2026-07-01 15:58:13',
            'created_at' => '2026-07-01 15:58:13',
            'updated_at' => '2026-07-01 15:58:13',
        ]);

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('0.body', 'Tell price please')
            ->assertJsonPath('0.canonical_order_at', '2026-07-01 14:57:22')
            ->assertJsonPath('1.body', 'you want one way right ?')
            ->assertJsonPath('1.canonical_order_at', '2026-07-01 14:58:13');
    }

    public function test_whatsapp_messages_use_whatsapp_timestamp_for_business_app_echo_ordering(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create(['phone' => '+447804700769', 'status' => 'Open', 'priority' => 'Normal']);

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.jobis-customer-0933',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Customer 09:33',
            'status' => 'received',
            'payload' => ['source' => 'history'],
            'whatsapp_timestamp' => '2026-06-26 09:33:14',
            'created_at' => '2026-06-26 10:33:15',
            'updated_at' => '2026-06-26 10:33:15',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.jobis-app-1018',
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'Business App 10:18',
            'status' => 'sent',
            'sent_by_name' => 'WhatsApp Business App',
            'payload' => ['source' => 'history'],
            'whatsapp_timestamp' => '2026-06-26 10:18:09',
            'created_at' => '2026-06-26 10:18:09',
            'updated_at' => '2026-06-26 10:18:09',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.jobis-customer-1129',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Customer 11:29',
            'status' => 'received',
            'payload' => ['source' => 'history'],
            'whatsapp_timestamp' => '2026-06-26 11:29:26',
            'created_at' => '2026-06-26 12:29:27',
            'updated_at' => '2026-06-26 12:29:27',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.jobis-app-1132',
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'Business App 11:32',
            'status' => 'sent',
            'sent_by_name' => 'WhatsApp Business App',
            'payload' => ['source' => 'history'],
            'whatsapp_timestamp' => '2026-06-26 11:32:59',
            'created_at' => '2026-06-26 11:32:59',
            'updated_at' => '2026-06-26 11:32:59',
        ]);

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('0.body', 'Customer 09:33')
            ->assertJsonPath('0.direction', 'inbound')
            ->assertJsonPath('0.canonical_order_at', '2026-06-26 09:33:14')
            ->assertJsonPath('1.body', 'Business App 10:18')
            ->assertJsonPath('1.direction', 'outbound_app')
            ->assertJsonPath('1.canonical_order_at', '2026-06-26 10:18:09')
            ->assertJsonPath('2.body', 'Customer 11:29')
            ->assertJsonPath('2.direction', 'inbound')
            ->assertJsonPath('2.canonical_order_at', '2026-06-26 11:29:26')
            ->assertJsonPath('3.body', 'Business App 11:32')
            ->assertJsonPath('3.direction', 'outbound_app')
            ->assertJsonPath('3.canonical_order_at', '2026-06-26 11:32:59');
    }

    public function test_repair_message_order_updates_outbound_admin_to_utc(): void
    {
        config(['app.timezone' => 'Europe/London']);
        $conversation = WhatsappConversation::create(['phone' => '+447700901075', 'status' => 'Open', 'priority' => 'Normal']);
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.repair-admin-order',
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'CRM local time should become UTC',
            'status' => 'sent',
            'sent_at' => '2026-07-01 15:58:13',
            'created_at' => '2026-07-01 15:58:13',
            'updated_at' => '2026-07-01 15:58:13',
        ]);
        DB::table('whatsapp_messages')->where('id', $message->id)->update([
            'canonical_order_at' => '2026-07-01 15:58:13',
            'canonical_order_sequence' => null,
        ]);

        $this->artisan('whatsapp:repair-message-order', ['--conversation-id' => $conversation->id, '--apply' => true])
            ->expectsOutputToContain('updated: 1')
            ->assertExitCode(0);

        $this->assertDatabaseHas('whatsapp_messages', [
            'id' => $message->id,
            'canonical_order_at' => '2026-07-01 14:58:13',
            'canonical_order_sequence' => $message->id,
        ]);
    }

    public function test_repair_message_order_apply_is_idempotent(): void
    {
        $conversation = WhatsappConversation::create(['phone' => '+447700900999', 'status' => 'Open', 'priority' => 'Normal']);
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.repair-order',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'What is your company name?',
            'status' => 'received',
            'whatsapp_timestamp' => '2026-06-29 11:20:40',
            'created_at' => '2026-06-29 12:20:41',
            'updated_at' => '2026-06-29 12:20:41',
        ]);
        DB::table('whatsapp_messages')->where('id', $message->id)->update([
            'canonical_order_at' => null,
            'canonical_order_sequence' => null,
        ]);

        $this->artisan('whatsapp:repair-message-order', ['--conversation-id' => $conversation->id, '--dry-run' => true])
            ->expectsOutputToContain('would update: 1')
            ->assertExitCode(0);

        $this->artisan('whatsapp:repair-message-order', ['--conversation-id' => $conversation->id, '--apply' => true])
            ->expectsOutputToContain('updated: 1')
            ->assertExitCode(0);

        $this->assertDatabaseHas('whatsapp_messages', [
            'id' => $message->id,
            'canonical_order_at' => '2026-06-29 11:20:40',
            'canonical_order_sequence' => $message->id,
        ]);

        $this->artisan('whatsapp:repair-message-order', ['--conversation-id' => $conversation->id, '--apply' => true])
            ->expectsOutputToContain('updated: 0')
            ->assertExitCode(0);
    }
    public function test_add_conversation_reuses_existing_phone_lead_thread(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Cherie White',
            'phone' => '+447784493119',
            'normalized_phone' => '447784493119',
            'destination' => '',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'value' => 0,
            'inquiry_status' => 'new',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation = WhatsappConversation::create([
            'phone' => '+447784493119',
            'lead_id' => $leadId,
            'customer_name' => 'Cherie White',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);

        $this->actingAs($admin)
            ->postJson('/api/whatsapp/conversations', [
                'phone' => '+44 7784 493119',
                'lead_id' => $leadId,
                'customer_name' => 'Cherie White',
                'status' => 'Open',
                'priority' => 'Normal',
            ])
            ->assertOk()
            ->assertJsonPath('id', $conversation->id);

        $this->assertSame(1, WhatsappConversation::query()->where('lead_id', $leadId)->where('phone', '+447784493119')->count());
    }
}
