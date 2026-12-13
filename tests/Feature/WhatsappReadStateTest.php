<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsappReadStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_conversation_marks_inbound_messages_read_and_clears_unread_count(): void
    {
        $admin = User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900111',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 2,
        ]);
        $inbound = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Please reply',
            'status' => 'received',
        ]);
        $outbound = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'Earlier reply',
            'status' => 'sent',
        ]);

        $this->actingAs($admin)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', 0)
            ->assertJsonPath('conversation.unread_count', 0);

        $this->assertSame(0, (int) $conversation->fresh()->unread_count);
        $this->assertNotNull($inbound->fresh()->read_at);
        $this->assertNotNull($inbound->fresh()->seen_at);
        $this->assertNull($outbound->fresh()->read_at);
    }

    public function test_agent_cannot_mark_unassigned_conversation_read(): void
    {
        $agent = User::factory()->create([
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900222',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 1,
        ]);

        $this->actingAs($agent)
            ->postJson("/api/whatsapp/conversations/{$conversation->id}/read")
            ->assertForbidden();

        $this->assertSame(1, (int) $conversation->fresh()->unread_count);
    }

    public function test_repair_command_marks_history_only_conversations_read(): void
    {
        $conversation = WhatsappConversation::create([
            'phone' => '+447700900333',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 9,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Old imported history',
            'status' => 'received',
            'payload' => ['source' => 'history'],
        ]);

        $this->artisan('whatsapp:repair-read-states')
            ->assertSuccessful();

        $this->assertSame(0, (int) $conversation->fresh()->unread_count);
        $this->assertNotNull(WhatsappMessage::query()->where('conversation_id', $conversation->id)->first()->read_at);
    }
}
