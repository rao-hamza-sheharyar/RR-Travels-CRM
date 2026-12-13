<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AgentInquiryWhatsappLinkingTest extends TestCase
{
    use RefreshDatabase;

    public function test_agents_only_receive_their_assigned_inquiries_grouped_by_activity(): void
    {
        $jenny = $this->agent('Jenny');
        $peter = $this->agent('Peter');

        $todayLead = $this->lead($jenny, '+447700900001', ['name' => 'Jenny Today', 'last_message_at' => now()->subHour()]);
        $yesterdayLead = $this->lead($jenny, '+447700900002', ['name' => 'Jenny Yesterday', 'last_message_at' => now()->subDay()->addHour()]);
        $olderLead = $this->lead($jenny, '+447700900003', ['name' => 'Jenny Older', 'last_message_at' => now()->subDays(10)]);
        $this->lead($peter, '+447700900004', ['name' => 'Peter Hidden', 'last_message_at' => now()]);
        $this->lead(null, '+447700900005', ['name' => 'Unassigned Hidden', 'last_message_at' => now()]);

        $response = $this->actingAs($jenny)->getJson('/api/inquiries?per_page=20');

        $response->assertOk()
            ->assertJsonPath('view_mode', 'my_assigned')
            ->assertJsonPath('groups.today.count', 1)
            ->assertJsonPath('groups.yesterday.count', 1)
            ->assertJsonPath('groups.older.count', 1);

        $ids = collect($response->json('leads'))->pluck('id')->all();
        $this->assertContains($todayLead, $ids);
        $this->assertContains($yesterdayLead, $ids);
        $this->assertContains($olderLead, $ids);
        $this->assertCount(3, $ids);
        $response->assertJsonMissing(['name' => 'Peter Hidden']);
        $response->assertJsonMissing(['name' => 'Unassigned Hidden']);
    }

    public function test_open_whatsapp_uses_linked_conversation_and_direct_access_is_scoped(): void
    {
        $jenny = $this->agent('Jenny');
        $peter = $this->agent('Peter');
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Jenny Chat',
            'phone' => '+447700900111',
            'status' => 'Open',
            'priority' => 'Normal',
            'assigned_to' => $jenny->id,
            'last_message_at' => now(),
        ]);
        $leadId = $this->lead($jenny, '+447700900111', [
            'name' => 'Jenny Chat',
            'whatsapp_conversation_id' => $conversation->id,
        ]);
        $conversation->update(['lead_id' => $leadId]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.agent-link-1',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Exact chat message',
            'customer_number' => '+447700900111',
            'status' => 'received',
            'payload' => [],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($jenny)
            ->getJson('/api/inquiries?q=Jenny%20Chat')
            ->assertOk()
            ->assertJsonPath('leads.0.whatsapp_conversation_id', $conversation->id)
            ->assertJsonPath('leads.0.whatsapp_conversation_exists', true);

        $this->actingAs($jenny)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonFragment(['display_text' => 'Exact chat message']);

        $this->actingAs($peter)
            ->getJson("/api/whatsapp/conversations/{$conversation->id}/messages")
            ->assertForbidden();
    }

    public function test_whatsapp_conversation_search_includes_old_assigned_conversations(): void
    {
        $jenny = $this->agent('Jenny');
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Old Customer',
            'phone' => '+44 7700 900 222',
            'status' => 'Open',
            'priority' => 'Normal',
            'assigned_to' => $jenny->id,
            'last_message_at' => now()->subMonths(3),
        ]);
        $leadId = $this->lead($jenny, '07700900222', [
            'name' => 'Old Customer',
            'last_message_at' => now()->subMonths(3),
            'whatsapp_conversation_id' => $conversation->id,
        ]);
        $conversation->update(['lead_id' => $leadId]);

        $this->actingAs($jenny)
            ->getJson('/api/whatsapp/conversations?paginated=1&search=07700900222')
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id);
    }

    public function test_link_assigned_leads_command_does_not_auto_link_ambiguous_phone_matches(): void
    {
        $jenny = $this->agent('Jenny');
        $leadId = $this->lead($jenny, '+447700900333', ['name' => 'Ambiguous Lead']);
        WhatsappConversation::create(['customer_name' => 'A', 'phone' => '+447700900333', 'status' => 'Open', 'priority' => 'Normal']);
        WhatsappConversation::create(['customer_name' => 'B', 'phone' => '07700900333', 'status' => 'Open', 'priority' => 'Normal']);

        $this->artisan('whatsapp:link-assigned-leads')->assertExitCode(0);

        $this->assertDatabaseHas('crm_leads', [
            'id' => $leadId,
            'whatsapp_conversation_id' => null,
        ]);
    }

    public function test_agent_endpoints_are_paginated_and_whatsapp_initial_messages_are_limited(): void
    {
        config([
            'services.whatsapp.access_token' => 'disabled-for-read-only-tests',
            'services.whatsapp.phone_number_id' => 'disabled-for-read-only-tests',
        ]);

        $jenny = $this->agent('Jenny');
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Paged Customer',
            'phone' => '+447700900444',
            'status' => 'Open',
            'priority' => 'Normal',
            'assigned_to' => $jenny->id,
            'last_message_at' => now(),
        ]);
        $leadId = $this->lead($jenny, '+447700900444', [
            'name' => 'Paged Customer',
            'whatsapp_conversation_id' => $conversation->id,
        ]);
        $conversation->update(['lead_id' => $leadId]);

        for ($i = 0; $i < 8; $i++) {
            $this->lead($jenny, '+4477009010'.$i, [
                'name' => 'Paged Lead '.$i,
                'last_message_at' => now()->subMinutes($i),
            ]);
        }

        for ($i = 1; $i <= 150; $i++) {
            WhatsappMessage::create([
                'conversation_id' => $conversation->id,
                'whatsapp_message_id' => 'wamid.pagination-'.$i,
                'direction' => $i % 2 === 0 ? 'outbound_admin' : 'inbound',
                'message_type' => 'text',
                'body' => 'Message '.$i,
                'customer_number' => '+447700900444',
                'status' => 'received',
                'payload' => [],
                'created_at' => now()->subMinutes(150 - $i),
                'updated_at' => now()->subMinutes(150 - $i),
            ]);
        }

        $inquiries = $this->actingAs($jenny)->getJson('/api/inquiries?per_page=3&page=1');
        $inquiries->assertOk()
            ->assertJsonPath('meta.per_page', 3)
            ->assertJsonPath('meta.has_more', true);
        $this->assertLessThanOrEqual(3, count($inquiries->json('leads')));

        $conversationList = $this->actingAs($jenny)->getJson('/api/whatsapp/conversations?paginated=1&per_page=20&search=447700900444');
        $conversationList->assertOk()->assertJsonPath('data.0.id', $conversation->id);

        $messages = $this->actingAs($jenny)->getJson("/api/whatsapp/conversations/{$conversation->id}/messages");
        $messages->assertOk();
        $this->assertCount(100, $messages->json());
        $this->assertSame('Message 51', $messages->json('0.display_text'));
        $this->assertSame('Message 150', $messages->json('99.display_text'));
    }

    private function agent(string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => strtolower($name).'@example.test',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function lead(?User $agent, string $phone, array $overrides = []): int
    {
        $now = now();

        return DB::table('crm_leads')->insertGetId(array_merge([
            'name' => 'Lead '.$phone,
            'phone' => $phone,
            'normalized_phone' => preg_replace('/\D+/', '', $phone),
            'email' => null,
            'destination' => 'Dubai',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'inquiry_status' => 'assigned',
            'assigned_agent_id' => $agent?->id,
            'first_inquiry_at' => $now,
            'last_message_at' => $now,
            'latest_message' => 'Latest message preview',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }
}
