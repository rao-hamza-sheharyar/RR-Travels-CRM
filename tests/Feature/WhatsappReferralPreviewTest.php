<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsappReferralPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbound_message_with_referral_payload_returns_referral_object_in_api(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'must_change_password' => false]);
        $conversation = $this->conversation();

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.referral-1',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Olá! Preenchi seu formulário e gostaria de saber mais sobre sua empresa.',
            'status' => 'received',
            'customer_number' => $conversation->phone,
            'payload' => [
                'message' => [
                    'type' => 'text',
                    'text' => ['body' => 'Olá! Preenchi seu formulário e gostaria de saber mais sobre sua empresa.'],
                    'referral' => [
                        'source_type' => 'ad',
                        'source_url' => 'https://fb.me/example-ad',
                        'headline' => 'Get the Best Flight Deals to GAMBIA',
                        'body' => 'Ready to travel to Banjul?',
                        'image_url' => 'https://example.test/ad.jpg',
                        'source_id' => '123456',
                    ],
                ],
            ],
            'whatsapp_timestamp' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('0.referral.title', 'Get the Best Flight Deals to GAMBIA')
            ->assertJsonPath('0.referral.source_url', 'https://fb.me/example-ad')
            ->assertJsonPath('0.original_body', 'Olá! Preenchi seu formulário e gostaria de saber mais sobre sua empresa.')
            ->assertJsonPath('0.display_body', 'Olá! Preenchi seu formulário e gostaria de saber mais sobre sua empresa.');
    }

    public function test_plain_inbound_message_still_renders_without_referral(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'must_change_password' => false]);
        $conversation = $this->conversation();

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.plain-1',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello from WhatsApp',
            'status' => 'received',
            'customer_number' => $conversation->phone,
            'payload' => ['message' => ['type' => 'text', 'text' => ['body' => 'Hello from WhatsApp']]],
            'whatsapp_timestamp' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('0.referral', null)
            ->assertJsonPath('0.original_body', 'Hello from WhatsApp')
            ->assertJsonPath('0.display_body', 'Hello from WhatsApp');
    }

    public function test_referral_backfill_dry_run_does_not_modify_data_and_apply_does_not_duplicate_messages(): void
    {
        $conversation = $this->conversation();
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.backfill-1',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'I want more details',
            'status' => 'received',
            'customer_number' => $conversation->phone,
            'payload' => [
                'message' => [
                    'text' => ['body' => 'I want more details'],
                    'referral' => [
                        'source_url' => 'https://fb.me/raw-lead',
                        'headline' => 'Summer Flight Deals',
                        'body' => 'UK to Gambia',
                    ],
                ],
            ],
        ]);

        $this->artisan('whatsapp:backfill-referral-previews', ['--dry-run' => true])->assertSuccessful();
        $this->assertArrayNotHasKey('referral_preview', $message->fresh()->payload);
        $this->assertSame(1, WhatsappMessage::count());

        $this->artisan('whatsapp:backfill-referral-previews', ['--apply' => true])->assertSuccessful();

        $freshPayload = $message->fresh()->payload;
        $this->assertSame('Summer Flight Deals', $freshPayload['referral_preview']['title']);
        $this->assertSame(1, WhatsappMessage::count());
    }

    private function conversation(): WhatsappConversation
    {
        return WhatsappConversation::create([
            'customer_name' => 'QA Referral Lead',
            'phone' => '+447849410802',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
            'last_message_at' => now(),
        ]);
    }
}
