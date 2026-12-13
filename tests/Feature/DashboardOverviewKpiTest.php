<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\LeadControlStatsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardOverviewKpiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        parent::tearDown();
        CarbonImmutable::setTestNow();
    }

    public function test_open_chats_count_only_includes_open_conversations(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15 10:00:00', 'Asia/Karachi'));
        $admin = $this->adminUser();

        WhatsappConversation::create([
            'phone' => '+923001111111',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);

        WhatsappConversation::create([
            'phone' => '+923002222222',
            'status' => 'Closed',
            'priority' => 'Normal',
        ]);

        WhatsappConversation::create([
            'phone' => '+923003333333',
            'status' => 'Resolved',
            'priority' => 'Normal',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/crm/overview')
            ->assertOk()
            ->assertJsonPath('stats.open_chats', 1);
    }

    public function test_pending_chats_counts_only_open_conversations_with_latest_inbound_message(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15 10:00:00', 'Asia/Karachi'));
        $admin = $this->adminUser();

        $pendingConversation = WhatsappConversation::create([
            'phone' => '+923001111111',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        DB::table('whatsapp_messages')->insert([
            'conversation_id' => $pendingConversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Customer needs reply',
            'status' => 'received',
            'created_at' => CarbonImmutable::parse('2026-06-15 09:00:00', 'Asia/Karachi'),
            'updated_at' => CarbonImmutable::parse('2026-06-15 09:00:00', 'Asia/Karachi'),
        ]);

        $adminRepliedConversation = WhatsappConversation::create([
            'phone' => '+923002222222',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        DB::table('whatsapp_messages')->insert([
            [
                'conversation_id' => $adminRepliedConversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Customer asked',
                'status' => 'received',
                'created_at' => CarbonImmutable::parse('2026-06-15 09:10:00', 'Asia/Karachi'),
                'updated_at' => CarbonImmutable::parse('2026-06-15 09:10:00', 'Asia/Karachi'),
            ],
            [
                'conversation_id' => $adminRepliedConversation->id,
                'direction' => 'outbound_admin',
                'message_type' => 'text',
                'body' => 'Admin replied',
                'status' => 'sent',
                'created_at' => CarbonImmutable::parse('2026-06-15 09:12:00', 'Asia/Karachi'),
                'updated_at' => CarbonImmutable::parse('2026-06-15 09:12:00', 'Asia/Karachi'),
            ],
        ]);

        $mobileRepliedConversation = WhatsappConversation::create([
            'phone' => '+923003333333',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        DB::table('whatsapp_messages')->insert([
            [
                'conversation_id' => $mobileRepliedConversation->id,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => 'Customer asked from mobile thread',
                'status' => 'received',
                'created_at' => CarbonImmutable::parse('2026-06-15 09:20:00', 'Asia/Karachi'),
                'updated_at' => CarbonImmutable::parse('2026-06-15 09:20:00', 'Asia/Karachi'),
            ],
            [
                'conversation_id' => $mobileRepliedConversation->id,
                'direction' => 'outbound_app',
                'message_type' => 'text',
                'body' => 'Mobile app replied',
                'status' => 'sent',
                'created_at' => CarbonImmutable::parse('2026-06-15 09:25:00', 'Asia/Karachi'),
                'updated_at' => CarbonImmutable::parse('2026-06-15 09:25:00', 'Asia/Karachi'),
            ],
        ]);

        $closedConversation = WhatsappConversation::create([
            'phone' => '+923004444444',
            'status' => 'Closed',
            'priority' => 'Normal',
        ]);
        DB::table('whatsapp_messages')->insert([
            'conversation_id' => $closedConversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Closed conversation should not be pending',
            'status' => 'received',
            'created_at' => CarbonImmutable::parse('2026-06-15 09:30:00', 'Asia/Karachi'),
            'updated_at' => CarbonImmutable::parse('2026-06-15 09:30:00', 'Asia/Karachi'),
        ]);

        $this->actingAs($admin)
            ->getJson('/api/crm/overview')
            ->assertOk()
            ->assertJsonPath('stats.pending_chats', 1);
    }

    public function test_dashboard_excludes_imported_history_only_conversations_from_open_and_pending_chats(): void
    {
        $admin = $this->adminUser();

        $liveConversation = WhatsappConversation::create([
            'phone' => '+923001111111',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 1,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $liveConversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Live customer message',
            'status' => 'received',
        ]);

        $historyConversation = WhatsappConversation::create([
            'phone' => '+923009999999',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 99,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $historyConversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Imported old history',
            'status' => 'received',
            'payload' => ['source' => 'history'],
        ]);

        $this->actingAs($admin)
            ->getJson('/api/crm/overview')
            ->assertOk()
            ->assertJsonPath('stats.open_chats', 1)
            ->assertJsonPath('stats.pending_chats', 1);
    }

    public function test_whatsapp_dashboard_stats_endpoint_matches_overview_cards(): void
    {
        $admin = $this->adminUser();
        $conversation = WhatsappConversation::create([
            'phone' => '+923001111111',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 1,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Customer needs attention',
            'status' => 'received',
        ]);

        $overview = $this->actingAs($admin)->getJson('/api/crm/overview')->assertOk()->json('stats');
        $whatsapp = $this->actingAs($admin)->getJson('/api/whatsapp/dashboard-stats')->assertOk()->json();

        $this->assertSame($whatsapp['open_chats'], $overview['open_chats']);
        $this->assertSame($whatsapp['pending_chats'], $overview['pending_chats']);
        $this->assertSame($whatsapp['unread_conversations'], $overview['unread_conversations']);
    }

    public function test_todays_leads_uses_asia_karachi_date_boundaries(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15 00:30:00', 'Asia/Karachi'));
        $admin = $this->adminUser();

        DB::table('crm_leads')->insert([
            [
                'name' => 'Today Lead',
                'source' => 'whatsapp',
                'destination' => 'Casablanca',
                'stage' => 'New Lead',
                'created_at' => CarbonImmutable::parse('2026-06-15 00:05:00', 'Asia/Karachi'),
                'updated_at' => CarbonImmutable::parse('2026-06-15 00:05:00', 'Asia/Karachi'),
            ],
            [
                'name' => 'Previous Day Lead',
                'source' => 'whatsapp',
                'destination' => 'Jeddah',
                'stage' => 'New Lead',
                'created_at' => CarbonImmutable::parse('2026-06-14 23:55:00', 'Asia/Karachi'),
                'updated_at' => CarbonImmutable::parse('2026-06-14 23:55:00', 'Asia/Karachi'),
            ],
        ]);

        $this->actingAs($admin)
            ->getJson('/api/crm/overview')
            ->assertOk()
            ->assertJsonPath('stats.todays_leads', 1);
    }

    public function test_dashboard_today_counts_match_lead_control_and_ignore_google_sheet_sync_activity(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-02 12:00:00', 'Asia/Karachi'));
        $admin = $this->adminUser();
        $agent = User::factory()->create([
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        DB::table('crm_leads')->insert([
            [
                'name' => 'Dashboard WhatsApp Lead',
                'phone' => '+447700900001',
                'normalized_phone' => '447700900001',
                'source' => 'whatsapp',
                'stage' => 'New Lead',
                'assigned_agent_id' => $agent->id,
                'first_inquiry_at' => '2026-07-02 09:00:00',
                'lead_received_at' => '2026-07-02 09:00:00',
                'created_at' => '2026-07-02 09:00:00',
                'updated_at' => '2026-07-02 09:00:00',
            ],
            [
                'name' => 'Dashboard Meta Lead',
                'phone' => '+447700900002',
                'normalized_phone' => '447700900002',
                'source' => 'meta_ads',
                'stage' => 'New Lead',
                'assigned_agent_id' => $agent->id,
                'first_inquiry_at' => '2026-07-02 09:30:00',
                'lead_received_at' => '2026-07-02 09:30:00',
                'created_at' => '2026-07-02 09:30:00',
                'updated_at' => '2026-07-02 09:30:00',
            ],
            [
                'name' => 'Synced Old Google Sheet Lead',
                'phone' => '+447700900003',
                'normalized_phone' => '447700900003',
                'source' => 'google_sheet',
                'stage' => 'New Lead',
                'first_inquiry_at' => '2026-06-20 10:00:00',
                'lead_received_at' => '2026-07-02 10:00:00',
                'imported_at' => '2026-07-02 10:00:00',
                'created_at' => '2026-06-20 10:00:00',
                'updated_at' => '2026-07-02 10:00:00',
            ],
        ]);

        $leadControl = app(LeadControlStatsService::class)->topStats(
            app(LeadControlStatsService::class)->baseQuery([
                'source' => 'all_separated',
                'date_from' => '2026-07-02',
                'date_to' => '2026-07-02',
            ], null, true)
        );

        $stats = $this->actingAs($admin)
            ->getJson('/api/crm/overview')
            ->assertOk()
            ->json('stats');

        $this->assertSame(2, $leadControl['new']);
        $this->assertSame(0, $leadControl['unassigned']);
        $this->assertSame($leadControl['new'], $stats['todays_leads']);
        $this->assertSame($leadControl['new'], $stats['selected_total_leads']);
        $this->assertSame($leadControl['unassigned'], $stats['unassigned_leads']);
        $this->assertSame(1, $stats['todays_whatsapp_leads']);
        $this->assertSame(1, $stats['selected_whatsapp_leads']);
        $this->assertSame(1, $stats['todays_meta_ads_leads']);
        $this->assertSame(1, $stats['selected_meta_ads_leads']);
        $this->assertSame(0, $stats['todays_google_sheet_leads']);
        $this->assertSame(0, $stats['selected_google_sheet_leads']);
        $this->assertSame(1, $stats['google_sheet_synced_today']);
    }

    private function adminUser(): User
    {
        return User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }
}
