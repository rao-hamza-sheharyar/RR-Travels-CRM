<?php

namespace Tests\Feature;

use App\Jobs\Process360DialogWebhook;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappWebhookEvent;
use App\Services\ThreeSixtyDialogWebhookNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ThreeSixtyDialogWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_360dialog_webhook_stores_raw_payload_and_dispatches_processing_job(): void
    {
        config(['services.360dialog.webhook_secret' => '']);
        Queue::fake();

        $payload = $this->inboundPayload('wamid.360.inbound.1', '923001234567', 'A.O.A');

        $this->postJson('/webhooks/whatsapp/360dialog', $payload)
            ->assertOk()
            ->assertJsonPath('received', true)
            ->assertJsonPath('provider', '360dialog');

        $event = WhatsappWebhookEvent::query()->first();

        $this->assertSame('360dialog', $event->provider);
        $this->assertSame('360dialog_webhook_post', $event->event_type);
        $this->assertSame('messages', $event->raw_event_type);
        $this->assertSame('queued', $event->status);

        Queue::assertPushed(Process360DialogWebhook::class, fn (Process360DialogWebhook $job) => $job->webhookEventId === $event->id);
    }

    public function test_360dialog_webhook_missing_production_secret_is_rejected(): void
    {
        $originalEnvironment = app()->environment();
        app()->detectEnvironment(fn () => 'production');
        config(['services.360dialog.webhook_secret' => '']);
        Queue::fake();

        try {
            $this->postJson('/webhooks/whatsapp/360dialog', $this->inboundPayload('wamid.360.missing.secret', '923001234567', 'A.O.A'))
                ->assertForbidden();
        } finally {
            app()->detectEnvironment(fn () => $originalEnvironment);
        }

        Queue::assertNothingPushed();
    }
    public function test_360dialog_normalizer_saves_inbound_customer_message(): void
    {
        $raw = WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => '360dialog_webhook_post',
            'raw_event_type' => 'messages',
            'status' => 'queued',
            'payload' => $this->inboundPayload('wamid.360.inbound.2', '923001234567', 'Need 2 tickets London to Jeddah'),
        ]);

        app(ThreeSixtyDialogWebhookNormalizer::class)->process($raw);

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.360.inbound.2',
            'direction' => 'inbound',
            'body' => 'Need 2 tickets London to Jeddah',
            'customer_number' => '+923001234567',
            'status' => 'received',
        ]);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'provider' => '360dialog',
            'event_type' => 'message_inbound',
            'raw_event_type' => 'messages',
            'whatsapp_message_id' => 'wamid.360.inbound.2',
        ]);
    }

    public function test_360dialog_normalizer_saves_business_app_echo_as_outbound_app(): void
    {
        $raw = WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => '360dialog_webhook_post',
            'raw_event_type' => 'smb_message_echoes',
            'status' => 'queued',
            'payload' => $this->smbEchoPayload('wamid.360.echo.1', '923001234567', 'Replied from WhatsApp Business App'),
        ]);

        app(ThreeSixtyDialogWebhookNormalizer::class)->process($raw);

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.360.echo.1',
            'direction' => 'outbound_app',
            'body' => 'Replied from WhatsApp Business App',
            'customer_number' => '+923001234567',
            'sent_by_name' => 'WhatsApp Business App',
        ]);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'provider' => '360dialog',
            'event_type' => 'message_outbound_app',
            'raw_event_type' => 'smb_message_echoes',
            'whatsapp_message_id' => 'wamid.360.echo.1',
        ]);
    }

    public function test_360dialog_normalizer_updates_message_status(): void
    {
        $conversation = WhatsappConversation::create([
            'phone' => '+923001234567',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);

        WhatsappMessage::create([
            'whatsapp_message_id' => 'wamid.360.status.1',
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'Ticket details sent',
            'status' => 'sent',
            'customer_number' => '+923001234567',
        ]);

        $raw = WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => '360dialog_webhook_post',
            'raw_event_type' => 'statuses',
            'status' => 'queued',
            'payload' => $this->statusPayload('wamid.360.status.1', 'read'),
        ]);

        app(ThreeSixtyDialogWebhookNormalizer::class)->process($raw);

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.360.status.1',
            'status' => 'read',
        ]);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'provider' => '360dialog',
            'event_type' => 'message_status',
            'raw_event_type' => 'statuses',
            'whatsapp_message_id' => 'wamid.360.status.1',
            'status' => 'read',
        ]);
    }

    public function test_360dialog_unknown_payload_is_logged_without_failing(): void
    {
        $raw = WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => '360dialog_webhook_post',
            'raw_event_type' => 'unknown',
            'status' => 'queued',
            'payload' => ['event' => 'future_event', 'payload' => ['safe' => true]],
        ]);

        app(ThreeSixtyDialogWebhookNormalizer::class)->process($raw);

        $this->assertDatabaseHas('whatsapp_webhook_events', [
            'provider' => '360dialog',
            'event_type' => 'unmapped_payload',
            'raw_event_type' => 'unknown',
            'status' => 'received',
        ]);
        $this->assertSame('processed', $raw->fresh()->status);
    }

    public function test_admin_diagnostics_include_360dialog_summary(): void
    {
        WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => 'message_outbound_app',
            'raw_event_type' => 'smb_message_echoes',
            'status' => 'sent',
            'payload' => [],
            'processed_at' => now(),
        ]);
        WhatsappWebhookEvent::create([
            'provider' => '360dialog',
            'event_type' => 'message_inbound',
            'raw_event_type' => 'messages',
            'status' => 'received',
            'payload' => [],
            'processed_at' => now(),
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)
            ->getJson('/api/whatsapp/diagnostics')
            ->assertOk()
            ->assertJsonPath('env_config.provider', 'meta_direct')
            ->assertJsonPath('three_sixty_dialog.provider_active', false)
            ->assertJsonPath('three_sixty_dialog.webhook_url', url('/webhooks/whatsapp/360dialog'))
            ->assertJsonPath('three_sixty_dialog.smb_message_echoes_count', 1)
            ->assertJsonPath('three_sixty_dialog.inbound_messages_count', 1);
    }

    private function inboundPayload(string $messageId, string $from, string $body): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '+44 20 7078 8885',
                            'phone_number_id' => '360dialog-phone-id',
                        ],
                        'contacts' => [[
                            'wa_id' => $from,
                            'profile' => ['name' => 'Pakistani Customer'],
                        ]],
                        'messages' => [[
                            'id' => $messageId,
                            'from' => $from,
                            'timestamp' => '1780000000',
                            'type' => 'text',
                            'text' => ['body' => $body],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function smbEchoPayload(string $messageId, string $customerNumber, string $body): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'smb_message_echoes',
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '+44 20 7078 8885',
                            'phone_number_id' => '360dialog-phone-id',
                        ],
                        'contacts' => [[
                            'wa_id' => $customerNumber,
                            'profile' => ['name' => 'Pakistani Customer'],
                        ]],
                        'smb_message_echoes' => [[
                            'id' => $messageId,
                            'from' => '+44 20 7078 8885',
                            'to' => $customerNumber,
                            'timestamp' => '1780000100',
                            'type' => 'text',
                            'text' => ['body' => $body],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function statusPayload(string $messageId, string $status): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'statuses' => [[
                            'id' => $messageId,
                            'status' => $status,
                            'timestamp' => '1780000200',
                            'recipient_id' => '923001234567',
                        ]],
                    ],
                ]],
            ]],
        ];
    }
}
