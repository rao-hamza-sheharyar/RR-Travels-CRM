<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsappHistoryWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_messages_create_conversation_and_preserve_directions_without_duplicates(): void
    {
        config([
            'services.whatsapp.app_secret' => '',
            'services.whatsapp.expected_phone' => '+44 20 7078 8885',
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['display_phone_number' => '+44 20 7078 8885'],
                        'contacts' => [['wa_id' => '923001112233', 'profile' => ['name' => 'History Customer']]],
                        'history' => [[
                            'id' => 'history-batch-1',
                            'messages' => [[
                                'id' => 'wamid.history-inbound-1',
                                'from' => '923001112233',
                                'timestamp' => '1780000000',
                                'type' => 'text',
                                'text' => ['body' => 'Old customer message'],
                            ], [
                                'id' => 'wamid.history-outbound-1',
                                'to' => '923001112233',
                                'from_me' => true,
                                'timestamp' => '1780000060',
                                'type' => 'text',
                                'text' => ['body' => 'Old app reply'],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 2);

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 0);

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.history-inbound-1',
            'direction' => 'inbound',
            'body' => 'Old customer message',
            'customer_number' => '+923001112233',
        ]);
        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.history-outbound-1',
            'direction' => 'outbound_app',
            'body' => 'Old app reply',
            'customer_number' => '+923001112233',
        ]);
        $this->assertDatabaseHas('whatsapp_conversations', [
            'phone' => '+923001112233',
            'customer_name' => 'History Customer',
        ]);
        $this->assertDatabaseHas('crm_leads', [
            'normalized_phone' => '923001112233',
            'first_message' => 'Old customer message',
            'latest_message' => 'Old customer message',
            'source' => 'whatsapp',
        ]);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('crm_leads')->where('normalized_phone', '923001112233')->count());
        $this->assertSame(1, WhatsappConversation::query()->where('phone', '+923001112233')->count());
        $this->assertSame(2, WhatsappMessage::query()->count());
        $this->assertSame(2, WhatsappWebhookEvent::query()->where('event_type', 'history')->count());
        $this->assertSame(2, WhatsappWebhookEvent::query()->where('event_type', 'history_message_imported')->count());

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $this->actingAs($admin)
            ->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonPath('0.last_message_preview', 'Old app reply')
            ->assertJsonPath('0.last_message_direction', 'outbound_app');
    }

    public function test_history_import_error_is_recorded_without_failing_webhook(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'history' => [[
                            'messages' => [[
                                'id' => 'wamid.history-missing-phone',
                                'type' => 'text',
                                'text' => ['body' => 'No customer number'],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 0);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'event_type' => 'history_import_skipped',
            'whatsapp_message_id' => 'wamid.history-missing-phone',
            'status' => 'no_customer_number',
        ]);
        $this->assertDatabaseMissing('whatsapp_webhook_events', [
            'event_type' => 'history_import_error',
            'whatsapp_message_id' => 'wamid.history-missing-phone',
        ]);
    }

    public function test_admin_diagnostics_include_history_counts(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/diagnostics')
            ->assertOk()
            ->assertJsonPath('webhook.history_events_received', 0)
            ->assertJsonPath('webhook.history_messages_imported', 0)
            ->assertJsonPath('webhook.history_import_errors', 0);
    }

    public function test_existing_raw_history_can_be_reprocessed_without_duplicates(): void
    {
        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'contacts' => [['wa_id' => '923004445566']],
                        'history' => [[
                            'threads' => [[
                                'messages' => [[
                                    'id' => 'wamid.history-backfill-1',
                                    'from' => '923004445566',
                                    'type' => 'text',
                                    'timestamp' => '1780000100',
                                    'text' => ['body' => 'Backfilled customer message'],
                                    'history_context' => ['source' => 'dualhook'],
                                ]],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        WhatsappWebhookEvent::create([
            'event_type' => 'webhook_post',
            'status' => 'received',
            'payload' => $payload,
        ]);

        $this->artisan('whatsapp:reprocess-history')->assertSuccessful();
        $this->artisan('whatsapp:reprocess-history')->assertSuccessful();

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.history-backfill-1',
            'direction' => 'inbound',
            'body' => 'Backfilled customer message',
        ]);
        $this->assertSame(1, WhatsappMessage::query()->where('whatsapp_message_id', 'wamid.history-backfill-1')->count());
    }

    public function test_reprocess_history_can_target_late_history_rows_by_id_range(): void
    {
        WhatsappWebhookEvent::create([
            'event_type' => 'webhook_post',
            'status' => 'received',
            'payload' => [
                'entry' => [[
                    'changes' => [[
                        'value' => ['messages' => []],
                    ]],
                ]],
            ],
        ]);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'history' => [[
                            'threads' => [[
                                'messages' => [[
                                    'id' => 'wamid.history-targeted-range-1',
                                    'from' => '923007778888',
                                    'type' => 'text',
                                    'timestamp' => '1780000150',
                                    'text' => ['body' => 'Targeted range import'],
                                ]],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        $historyEvent = WhatsappWebhookEvent::create([
            'event_type' => 'webhook_post',
            'status' => 'received',
            'payload' => $payload,
        ]);

        WhatsappWebhookEvent::create([
            'event_type' => 'webhook_post',
            'status' => 'received',
            'payload' => [
                'entry' => [[
                    'changes' => [[
                        'value' => ['messages' => []],
                    ]],
                ]],
            ],
        ]);

        $this->artisan('whatsapp:reprocess-history', [
            '--history-only' => true,
            '--from-id' => $historyEvent->id,
            '--to-id' => $historyEvent->id,
            '--limit' => 10000,
        ])
            ->expectsOutput('ID range scanned: '.$historyEvent->id.'-'.$historyEvent->id)
            ->expectsOutput('Raw webhook rows processed: 1')
            ->expectsOutput('History events found: 1')
            ->expectsOutput('History threads found: 1')
            ->expectsOutput('History messages discovered: 1')
            ->expectsOutput('Imported missing messages: 1')
            ->assertSuccessful();

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.history-targeted-range-1',
            'body' => 'Targeted range import',
        ]);
    }

    public function test_rebuild_index_makes_history_only_conversation_searchable_in_inbox(): void
    {
        $admin = User::factory()->create(['role' => 'Super Admin', 'subscription' => 'active', 'status' => 'Active']);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'History Only Customer',
            'phone' => '+923009991111',
            'status' => 'Open',
            'priority' => 'Normal',
            'last_message_at' => null,
        ]);

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.history-visible-1',
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'This is john from RR Travels',
            'status' => 'sent',
            'customer_number' => '+923009991111',
            'whatsapp_timestamp' => now()->subDays(20),
            'payload' => ['source' => 'history'],
        ]);

        $this->artisan('whatsapp:rebuild-conversation-index', [
            '--from-conversation-id' => $conversation->id,
        ])
            ->expectsOutput('conversations_scanned: 1')
            ->expectsOutput('latest_message_fields_updated: 1')
            ->assertSuccessful();

        $this->assertNotNull($conversation->fresh()->last_message_at);

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/conversations?search='.urlencode('This is john from RR Travels'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $conversation->id)
            ->assertJsonPath('0.last_message_preview', 'This is john from RR Travels');

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/conversations?paginated=1&mode=history&per_page=20&search='.urlencode('This is john from RR Travels'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.mode', 'history')
            ->assertJsonPath('data.0.id', $conversation->id)
            ->assertJsonPath('data.0.has_imported_history', true)
            ->assertJsonPath('data.0.matching_message_preview', 'This is john from RR Travels')
            ->assertJsonPath('data.0.history_message_count', 1);

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('0.display_text', 'This is john from RR Travels');
    }

    public function test_thread_history_message_is_imported_from_dualhook_payload(): void
    {
        config([
            'services.whatsapp.app_secret' => '',
            'services.whatsapp.expected_phone' => '+44 20 7078 8885',
        ]);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['display_phone_number' => '+44 20 7078 8885'],
                        'history' => [[
                            'threads' => [[
                                'id' => 'thread-1',
                                'messages' => [[
                                    'id' => 'wamid.thread-history-1',
                                    'from' => '923009998877',
                                    'type' => 'text',
                                    'timestamp' => '1780000200',
                                    'text' => ['body' => 'Thread body imported'],
                                    'history_context' => ['thread_index' => 0],
                                ]],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 1);

        $message = WhatsappMessage::query()->where('whatsapp_message_id', 'wamid.thread-history-1')->firstOrFail();
        $this->assertSame('Thread body imported', $message->body);
        $this->assertSame('+923009998877', $message->customer_number);
        $this->assertSame(['thread_index' => 0], data_get($message->payload, 'history_context'));
    }

    public function test_thread_history_outbound_business_from_uses_thread_customer_number(): void
    {
        config([
            'services.whatsapp.app_secret' => '',
            'services.whatsapp.expected_phone' => '+44 20 7078 8885',
        ]);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['display_phone_number' => '+44 20 7078 8885'],
                        'history' => [[
                            'history_context' => ['customer_wa_id' => '923008887777'],
                            'threads' => [[
                                'history_context' => ['customer_phone' => '923008887777'],
                                'messages' => [[
                                    'id' => 'wamid.thread-outbound-business-1',
                                    'from' => '442070788885',
                                    'type' => 'text',
                                    'timestamp' => '1780000250',
                                    'text' => ['body' => 'This is john from RR Travels'],
                                ]],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 1);

        $this->assertDatabaseHas('whatsapp_conversations', [
            'phone' => '+923008887777',
        ]);
        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.thread-outbound-business-1',
            'direction' => 'outbound_app',
            'customer_number' => '+923008887777',
            'body' => 'This is john from RR Travels',
        ]);
    }

    public function test_metadata_only_history_is_skipped_without_parse_error(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'history' => [[
                            'id' => 'history-metadata-only',
                            'threads' => [],
                            'history_context' => ['page' => 1],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 0);

        $this->assertSame(0, WhatsappMessage::query()->count());
        $this->assertSame(0, WhatsappWebhookEvent::query()->where('event_type', 'history_import_error')->count());
    }

    public function test_thread_history_media_without_text_uses_readable_label(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'history' => [[
                            'threads' => [[
                                'messages' => [[
                                    'id' => 'wamid.thread-photo-1',
                                    'from' => '923001234123',
                                    'type' => 'image',
                                    'timestamp' => '1780000300',
                                    'image' => ['id' => 'media-photo-id'],
                                ]],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 1);

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.thread-photo-1',
            'message_type' => 'image',
            'body' => '[Photo]',
            'media_url' => 'media-photo-id',
        ]);
    }

    public function test_thread_history_duplicate_message_id_does_not_duplicate(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'history' => [[
                            'threads' => [[
                                'messages' => [[
                                    'id' => 'wamid.thread-duplicate-1',
                                    'from' => '923005551111',
                                    'type' => 'text',
                                    'timestamp' => '1780000400',
                                    'text' => ['body' => 'Only once'],
                                ]],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)->assertOk();
        $this->postJson('/webhooks/whatsapp', $payload)->assertOk();

        $this->assertSame(1, WhatsappMessage::query()->where('whatsapp_message_id', 'wamid.thread-duplicate-1')->count());
    }

    public function test_thread_history_edit_message_body_is_handled_safely(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'history' => [[
                            'threads' => [[
                                'messages' => [[
                                    'id' => 'wamid.thread-edited-1',
                                    'from' => '923006662222',
                                    'type' => 'text',
                                    'timestamp' => '1780000500',
                                    'edit' => [
                                        'message' => [
                                            'type' => 'text',
                                            'text' => ['body' => 'Edited message body'],
                                        ],
                                    ],
                                ]],
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJsonPath('messages_stored', 1);

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.thread-edited-1',
            'body' => 'Edited message body',
        ]);
    }
}
