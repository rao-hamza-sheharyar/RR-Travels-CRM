<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WhatsappUnsupportedMessageRepairTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbound_nested_text_is_saved_and_returned_to_whatsapp_inbox(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = $this->webhookPayload([
            'id' => 'wamid.mustapha-text-1',
            'from' => '447387922114',
            'timestamp' => '1780000000',
            'type' => 'text',
            'message' => ['body' => 'Mustapha needs a Casablanca flight'],
        ]);

        $this->postJson('/webhooks/whatsapp', $payload)->assertOk();

        $message = WhatsappMessage::query()->where('whatsapp_message_id', 'wamid.mustapha-text-1')->firstOrFail();
        $this->assertSame('Mustapha needs a Casablanca flight', $message->body);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$message->conversation_id}/messages")
            ->assertOk()
            ->assertJsonPath('0.display_text', 'Mustapha needs a Casablanca flight');
        $this->actingAs($admin)
            ->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonPath('0.last_message_preview', 'Mustapha needs a Casablanca flight');
    }

    public function test_media_without_caption_uses_friendly_label(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $this->postJson('/webhooks/whatsapp', $this->webhookPayload([
            'id' => 'wamid.mustapha-audio-1',
            'from' => '447387922114',
            'timestamp' => '1780000060',
            'type' => 'voice',
            'audio' => ['id' => 'media-audio-1', 'mime_type' => 'audio/ogg'],
        ]))->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.mustapha-audio-1',
            'body' => '[Audio]',
        ]);
    }

    public function test_text_webhook_does_not_create_extra_unsupported_message(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $payload = $this->webhookPayload([
            'id' => 'wamid.clean-text-1',
            'from' => '447387922114',
            'timestamp' => '1780000090',
            'type' => 'text',
            'text' => ['body' => 'Hi, I need a ticket price'],
        ]);

        $this->postJson('/webhooks/whatsapp', $payload)->assertOk()->assertJsonPath('messages_stored', 1);
        $this->postJson('/webhooks/whatsapp', $payload)->assertOk()->assertJsonPath('messages_stored', 1);

        $this->assertSame(1, WhatsappMessage::query()->where('whatsapp_message_id', 'wamid.clean-text-1')->count());
        $this->assertDatabaseMissing('whatsapp_messages', ['body' => '[Unsupported WhatsApp message]']);
        $this->assertDatabaseMissing('whatsapp_messages', ['body' => '[unsupported]']);
    }

    public function test_reaction_webhook_attaches_emoji_to_target_message_without_chat_bubble(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $conversation = WhatsappConversation::create([
            'customer_name' => 'Mustapha Sillah',
            'phone' => '447387922114',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.outbound-target-1',
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'Can I help with flights?',
            'status' => 'sent',
            'customer_number' => '447387922114',
        ]);

        $payload = $this->webhookPayload([
            'id' => 'wamid.reaction-1',
            'from' => '447387922114',
            'timestamp' => '1780000100',
            'type' => 'reaction',
            'reaction' => [
                'message_id' => 'wamid.outbound-target-1',
                'emoji' => '👍',
            ],
        ]);

        $this->postJson('/webhooks/whatsapp', $payload)->assertOk();
        $this->postJson('/webhooks/whatsapp', $payload)->assertOk();

        $this->assertDatabaseHas('whatsapp_message_reactions', [
            'target_whatsapp_message_id' => 'wamid.outbound-target-1',
            'emoji' => '👍',
        ]);
        $this->assertSame(1, DB::table('whatsapp_message_reactions')->where('target_whatsapp_message_id', 'wamid.outbound-target-1')->count());
        $this->assertDatabaseMissing('whatsapp_messages', ['whatsapp_message_id' => 'wamid.reaction-1']);
        $this->assertDatabaseMissing('whatsapp_messages', ['body' => '[Unsupported WhatsApp message]']);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $this->actingAs($admin)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('0.reactions.0.emoji', '👍');
    }

    public function test_reaction_without_target_is_system_event_not_unsupported(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $this->postJson('/webhooks/whatsapp', $this->webhookPayload([
            'id' => 'wamid.reaction-missing-target-1',
            'from' => '447387922114',
            'timestamp' => '1780000110',
            'type' => 'reaction',
            'reaction' => [
                'message_id' => 'wamid.unknown-target',
                'emoji' => '❤️',
            ],
        ]))->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.reaction-missing-target-1',
            'message_type' => 'reaction',
            'direction' => 'system',
            'body' => 'Customer reacted ❤️',
        ]);
        $this->assertDatabaseMissing('whatsapp_messages', ['body' => '[Unsupported WhatsApp message]']);
    }

    public function test_meta_unavailable_and_unknown_errors_use_professional_labels(): void
    {
        config(['services.whatsapp.app_secret' => '']);

        $elizabeth = $this->webhookPayloadFor('447714468321', 'Elizabeth', [
            'id' => 'wamid.elizabeth-unavailable-1',
            'from' => '447714468321',
            'timestamp' => '1780000120',
            'type' => 'unsupported',
            'errors' => [['code' => 131060, 'message' => 'This message is unavailable']],
        ]);
        $mustapha = $this->webhookPayloadFor('447387922114', 'Mustapha Sillah', [
            'id' => 'wamid.mustapha-unknown-1',
            'from' => '447387922114',
            'timestamp' => '1780000180',
            'type' => 'unsupported',
            'errors' => [['code' => 131051, 'message' => 'Message type unknown']],
        ]);

        $this->postJson('/webhooks/whatsapp', $elizabeth)->assertOk();
        $this->postJson('/webhooks/whatsapp', $mustapha)->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.elizabeth-unavailable-1',
            'body' => '[Message unavailable from WhatsApp]',
        ]);
        $this->assertDatabaseHas('whatsapp_messages', [
            'whatsapp_message_id' => 'wamid.mustapha-unknown-1',
            'body' => '[Unsupported WhatsApp message: unsupported]',
        ]);
        $this->assertDatabaseMissing('whatsapp_messages', ['body' => '[unsupported]']);
    }

    public function test_clean_unsupported_labels_command_is_dry_run_safe_and_idempotent(): void
    {
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Elizabeth',
            'phone' => '+447714468321',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Elizabeth',
            'phone' => '+447714468321',
            'normalized_phone' => '447714468321',
            'destination' => '',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'value' => 0,
            'inquiry_status' => 'new',
            'latest_message' => '[unsupported]',
            'first_inquiry_at' => now(),
            'last_message_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation->update(['lead_id' => $leadId]);
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.elizabeth-old-unavailable-1',
            'direction' => 'inbound',
            'message_type' => 'unsupported',
            'body' => '[unsupported]',
            'status' => 'received',
            'customer_number' => '+447714468321',
            'payload' => ['message' => ['type' => 'unsupported', 'errors' => [['code' => 131060]]]],
            'whatsapp_timestamp' => now(),
        ]);

        $this->artisan('whatsapp:clean-unsupported-labels --dry-run')->assertSuccessful();
        $this->assertSame('[unsupported]', $message->fresh()->body);

        $this->artisan('whatsapp:clean-unsupported-labels')->assertSuccessful();
        $this->artisan('whatsapp:clean-unsupported-labels')->assertSuccessful();

        $this->assertSame('[Message unavailable from WhatsApp]', $message->fresh()->body);
        $this->assertSame('[Message unavailable from WhatsApp]', DB::table('crm_leads')->where('id', $leadId)->value('latest_message'));
        $this->assertSame(1, WhatsappMessage::query()->where('whatsapp_message_id', 'wamid.elizabeth-old-unavailable-1')->count());
    }

    public function test_repair_command_is_dry_run_safe_and_idempotent(): void
    {
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Mustapha Sillah',
            'phone' => '+447387922114',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Mustapha Sillah',
            'phone' => '+447387922114',
            'normalized_phone' => '447387922114',
            'destination' => '',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'value' => 0,
            'inquiry_status' => 'new',
            'latest_message' => '[unsupported]',
            'first_inquiry_at' => now(),
            'last_message_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation->update(['lead_id' => $leadId]);
        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.mustapha-old-1',
            'direction' => 'inbound',
            'message_type' => 'image',
            'body' => '[unsupported]',
            'status' => 'received',
            'customer_number' => '+447387922114',
            'payload' => ['message' => ['type' => 'image', 'image' => ['id' => 'media-image-1', 'caption' => 'Passport photo']]],
            'whatsapp_timestamp' => now(),
        ]);

        $this->artisan('whatsapp:repair-unsupported --dry-run')->assertSuccessful();
        $this->assertSame('[unsupported]', $message->fresh()->body);

        $this->artisan('whatsapp:repair-unsupported')->assertSuccessful();
        $this->artisan('whatsapp:repair-unsupported')->assertSuccessful();

        $this->assertSame('Passport photo', $message->fresh()->body);
        $this->assertSame('Passport photo', DB::table('crm_leads')->where('id', $leadId)->value('latest_message'));
        $this->assertSame(1, WhatsappMessage::query()->where('whatsapp_message_id', 'wamid.mustapha-old-1')->count());
    }

    private function webhookPayload(array $message): array
    {
        return $this->webhookPayloadFor('447387922114', 'Mustapha Sillah', $message);
    }

    private function webhookPayloadFor(string $phone, string $name, array $message): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['display_phone_number' => '+44 20 7078 8885'],
                        'contacts' => [['wa_id' => $phone, 'profile' => ['name' => $name]]],
                        'messages' => [$message],
                    ],
                ]],
            ]],
        ];
    }
}
