<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\LeadInquiryService;
use App\Services\WhatsappInquiryLeadSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InquiryControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_inbound_messages_upsert_one_lead_by_normalized_phone(): void
    {
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Ali Customer', 'phone' => '+92 300 1234567',
            'status' => 'Open', 'priority' => 'Normal', 'unread_count' => 0,
        ]);
        $service = app(LeadInquiryService::class);
        $first = $service->syncWhatsappInbound($conversation, 'Need Umrah package');
        $second = $service->syncWhatsappInbound($conversation->fresh(), 'Travel next month');

        $this->assertSame($first, $second);
        $this->assertSame(1, DB::table('crm_leads')->count());
        $this->assertDatabaseHas('crm_leads', [
            'id' => $first, 'normalized_phone' => '923001234567',
            'first_message' => 'Need Umrah package', 'latest_message' => 'Travel next month',
            'source' => 'whatsapp',
        ]);
    }

    public function test_whatsapp_sync_backfills_missing_inbound_conversation_lead_with_media_preview(): void
    {
        $conversation = WhatsappConversation::create([
            'customer_name' => null,
            'phone' => '+44 7700 900111',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.photo.1',
            'direction' => 'inbound',
            'message_type' => 'image',
            'body' => null,
            'status' => 'received',
            'payload' => ['type' => 'image', 'image' => ['id' => 'media-1']],
            'whatsapp_timestamp' => now(),
        ]);

        $result = app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation);

        $this->assertTrue($result['created']);
        $this->assertDatabaseHas('crm_leads', [
            'id' => $result['lead_id'],
            'source' => 'whatsapp',
            'normalized_phone' => '447700900111',
            'latest_message' => '[Photo]',
            'whatsapp_conversation_id' => $conversation->id,
        ]);
        $this->assertDatabaseHas('whatsapp_conversations', ['id' => $conversation->id, 'lead_id' => $result['lead_id']]);
    }

    public function test_whatsapp_sync_assigns_latest_clear_agent_signature(): void
    {
        $sam = User::factory()->create(['name' => 'Sam', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active', 'must_change_password' => false]);
        $jenny = User::factory()->create(['name' => 'Jenny', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active', 'must_change_password' => false]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Lead Customer',
            'phone' => '+44 7700 900222',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'Regards Sam',
            'status' => 'sent',
            'payload' => ['text' => ['body' => 'Regards Sam']],
            'whatsapp_timestamp' => now()->subMinutes(10),
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'Regards Jenny',
            'status' => 'sent',
            'payload' => ['text' => ['body' => 'Regards Jenny']],
            'whatsapp_timestamp' => now()->subMinute(),
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Please send details',
            'status' => 'received',
            'payload' => ['text' => ['body' => 'Please send details']],
            'whatsapp_timestamp' => now(),
        ]);

        $result = app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation);

        $this->assertDatabaseHas('crm_leads', ['id' => $result['lead_id'], 'assigned_agent_id' => $jenny->id, 'owner' => 'Jenny']);
        $this->assertDatabaseHas('whatsapp_conversations', ['id' => $conversation->id, 'assigned_to' => $jenny->id]);
        $this->assertNotSame($sam->id, DB::table('crm_leads')->where('id', $result['lead_id'])->value('assigned_agent_id'));
    }

    public function test_business_app_signature_phrase_assigns_unassigned_conversation_to_agent(): void
    {
        $zoya = User::factory()->create(['name' => 'Zoya', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active', 'must_change_password' => false]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Prophet Ohene Piesie',
            'phone' => '+44 7767 012385',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'zoya here from rr travels',
            'status' => 'sent',
            'payload' => ['text' => ['body' => 'zoya here from rr travels']],
            'whatsapp_timestamp' => now()->subMinute(),
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Please send flight details',
            'status' => 'received',
            'payload' => ['text' => ['body' => 'Please send flight details']],
            'whatsapp_timestamp' => now(),
        ]);

        $result = app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation);

        $this->assertDatabaseHas('whatsapp_conversations', ['id' => $conversation->id, 'assigned_to' => $zoya->id]);
        $this->assertDatabaseHas('crm_leads', ['id' => $result['lead_id'], 'assigned_agent_id' => $zoya->id, 'owner' => 'Zoya']);
    }
    public function test_whatsapp_sync_leaves_fresh_inbound_without_agent_unassigned(): void
    {
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Fresh Lead',
            'phone' => '+44 7700 900333',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need flight quote',
            'status' => 'received',
            'payload' => ['text' => ['body' => 'Need flight quote']],
            'whatsapp_timestamp' => now(),
        ]);

        $result = app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation);

        $this->assertTrue($result['left_unassigned']);
        $this->assertDatabaseHas('crm_leads', ['id' => $result['lead_id'], 'assigned_agent_id' => null, 'inquiry_status' => 'new']);
    }

    public function test_whatsapp_sync_preserves_existing_manual_assignment(): void
    {
        $sam = User::factory()->create(['name' => 'Sam', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active', 'must_change_password' => false]);
        User::factory()->create(['name' => 'Jenny', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active', 'must_change_password' => false]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Manual Lead',
            'phone' => '+44 7700 900444',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Manual Lead',
            'phone' => '+44 7700 900444',
            'normalized_phone' => '447700900444',
            'destination' => '',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'owner' => 'Sam',
            'value' => 0,
            'inquiry_status' => 'assigned',
            'assigned_agent_id' => $sam->id,
            'whatsapp_conversation_id' => $conversation->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation->update(['lead_id' => $leadId]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outbound_app',
            'message_type' => 'text',
            'body' => 'Regards Jenny',
            'status' => 'sent',
            'payload' => ['text' => ['body' => 'Regards Jenny']],
            'whatsapp_timestamp' => now()->subMinute(),
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Thanks',
            'status' => 'received',
            'payload' => ['text' => ['body' => 'Thanks']],
            'whatsapp_timestamp' => now(),
        ]);

        app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation);

        $this->assertDatabaseHas('crm_leads', ['id' => $leadId, 'assigned_agent_id' => $sam->id, 'owner' => 'Sam']);
        $this->assertDatabaseHas('whatsapp_conversations', ['id' => $conversation->id, 'assigned_to' => $sam->id]);
    }

    public function test_whatsapp_inquiry_sync_command_is_idempotent_after_apply(): void
    {
        $agent = User::factory()->create(['name' => 'Jenny', 'role' => 'Agent', 'status' => 'Active', 'subscription' => 'active', 'must_change_password' => false]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Idempotent Lead',
            'phone' => '+44 7700 900477',
            'assigned_to' => $agent->id,
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need ticket options',
            'status' => 'received',
            'payload' => ['text' => ['body' => 'Need ticket options']],
            'whatsapp_timestamp' => now(),
        ]);

        $this->artisan('whatsapp:sync-inquiry-leads', ['--apply' => true])
            ->assertSuccessful();

        $this->artisan('whatsapp:sync-inquiry-leads', ['--dry-run' => true])
            ->expectsOutputToContain('missing leads would create: 0')
            ->expectsOutputToContain('assignment synced: 0')
            ->expectsOutputToContain('errors: 0')
            ->assertSuccessful();
    }

    public function test_whatsapp_lead_control_list_includes_backfilled_whatsapp_lead(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Control Visible',
            'phone' => '+44 7700 900555',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need Umrah from WhatsApp',
            'status' => 'received',
            'payload' => ['text' => ['body' => 'Need Umrah from WhatsApp']],
            'whatsapp_timestamp' => now(),
        ]);
        app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation);

        $this->actingAs($admin)->getJson('/api/inquiries?source=whatsapp')
            ->assertOk()
            ->assertJsonFragment(['source' => 'whatsapp'])
            ->assertJsonFragment(['latest_message' => 'Need Umrah from WhatsApp']);
    }

    public function test_phone_prefix_variants_normalize_to_same_whatsapp_lead(): void
    {
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Prefix Lead',
            'phone' => '+447729580061',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        DB::table('crm_leads')->insert([
            'name' => 'Meta Prefix Lead',
            'phone' => 'p:+447729580061',
            'normalized_phone' => '447729580061',
            'destination' => 'Gambia',
            'stage' => 'New Lead',
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:GAMBIA Leads:l:1025439303205919',
            'owner' => null,
            'value' => 0,
            'inquiry_status' => 'new',
            'first_inquiry_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello from WhatsApp',
            'status' => 'received',
            'payload' => ['text' => ['body' => 'Hello from WhatsApp']],
            'whatsapp_timestamp' => now(),
        ]);

        $result = app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation);

        $this->assertFalse($result['created']);
        $this->assertSame(1, DB::table('crm_leads')->count());
        $this->assertDatabaseHas('crm_leads', [
            'id' => $result['lead_id'],
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:GAMBIA Leads:l:1025439303205919',
            'whatsapp_conversation_id' => $conversation->id,
            'latest_message' => 'Hello from WhatsApp',
        ]);
    }

    public function test_whatsapp_sync_does_not_violate_source_record_unique_for_existing_meta_lead(): void
    {
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Existing Meta Lead',
            'phone' => 'P+447729580061',
            'normalized_phone' => '447729580061',
            'destination' => 'Gambia',
            'stage' => 'New Lead',
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:GAMBIA Leads:l:1025439303205919',
            'owner' => null,
            'value' => 0,
            'inquiry_status' => 'new',
            'first_inquiry_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'WhatsApp Name',
            'phone' => '447729580061',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need more info',
            'status' => 'received',
            'payload' => ['text' => ['body' => 'Need more info']],
            'whatsapp_timestamp' => now(),
        ]);

        app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation);
        app(WhatsappInquiryLeadSyncService::class)->syncConversation($conversation->fresh());

        $this->assertSame(1, DB::table('crm_leads')->count());
        $this->assertDatabaseHas('crm_leads', [
            'id' => $leadId,
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:GAMBIA Leads:l:1025439303205919',
            'whatsapp_conversation_id' => $conversation->id,
        ]);
    }

    public function test_merge_whatsapp_duplicates_dry_run_and_apply_are_idempotent(): void
    {
        $canonicalId = DB::table('crm_leads')->insertGetId([
            'name' => 'Canonical Meta Lead',
            'phone' => 'p:+447729580061',
            'normalized_phone' => '447729580061',
            'destination' => 'Gambia',
            'stage' => 'New Lead',
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:GAMBIA Leads:l:1',
            'owner' => null,
            'value' => 0,
            'inquiry_status' => 'new',
            'first_inquiry_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Duplicate WhatsApp',
            'phone' => '+447729580061',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        DB::table('crm_leads')->insert([
            'name' => 'Duplicate WhatsApp',
            'phone' => '+447729580061',
            'normalized_phone' => '447729580061',
            'destination' => '',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'source_record_id' => 'whatsapp-'.$conversation->id,
            'whatsapp_conversation_id' => $conversation->id,
            'latest_message' => 'WhatsApp latest',
            'owner' => null,
            'value' => 0,
            'inquiry_status' => 'new',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('inquiries:merge-whatsapp-duplicates', ['--dry-run' => true])
            ->expectsOutputToContain('duplicates found: 1')
            ->assertSuccessful();
        $this->assertSame(2, DB::table('crm_leads')->count());

        $this->artisan('inquiries:merge-whatsapp-duplicates', ['--apply' => true])
            ->expectsOutputToContain('merged: 1')
            ->assertSuccessful();
        $this->artisan('inquiries:merge-whatsapp-duplicates', ['--apply' => true])
            ->expectsOutputToContain('duplicates found: 0')
            ->assertSuccessful();

        $this->assertSame(1, DB::table('crm_leads')->count());
        $this->assertDatabaseHas('crm_leads', ['id' => $canonicalId, 'whatsapp_conversation_id' => $conversation->id, 'latest_message' => 'WhatsApp latest']);
        $this->assertDatabaseHas('whatsapp_conversations', ['id' => $conversation->id, 'lead_id' => $canonicalId]);
    }

    public function test_lead_control_does_not_double_count_linked_meta_ads_whatsapp_customer(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Linked Meta Customer',
            'phone' => '+447729580061',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Linked Meta Customer',
            'phone' => 'p:+447729580061',
            'normalized_phone' => '447729580061',
            'destination' => 'Gambia',
            'stage' => 'New Lead',
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:GAMBIA Leads:l:2',
            'whatsapp_conversation_id' => $conversation->id,
            'owner' => null,
            'value' => 0,
            'inquiry_status' => 'new',
            'first_inquiry_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversation->update(['lead_id' => $leadId]);

        $response = $this->actingAs($admin)->getJson('/api/inquiries?period=today&source=all_separated')->assertOk();

        $this->assertSame(1, collect($response->json('leads'))->where('normalized_phone', '447729580061')->count());
    }
    public function test_ingestion_audit_warns_when_google_csv_is_missing_or_stale(): void
    {
        $this->artisan('inquiries:ingestion-audit', ['--date' => 'today'])
            ->expectsOutputToContain('stale Google CSV file: yes')
            ->expectsOutputToContain('Google CSV modified at: missing')
            ->assertSuccessful();
    }
    public function test_google_sheet_import_uses_row_id_and_phone_without_duplicates(): void
    {
        $service = app(LeadInquiryService::class);
        $row = ['sheet_row_id' => 'sheet-22', 'name' => 'Sara', 'phone' => '+44 7700 900123', 'email' => 'sara@example.com', 'country' => 'Turkey', 'message' => 'Need two tickets'];
        $this->assertTrue($service->import($row, 'google_sheet')['created']);
        $this->assertFalse($service->import([...$row, 'message' => 'Updated inquiry'], 'google_sheet')['created']);
        $this->assertSame(1, DB::table('crm_leads')->count());
        $this->assertDatabaseHas('crm_leads', ['source_record_id' => 'sheet-22', 'latest_message' => 'Updated inquiry']);
    }

    public function test_agent_only_sees_assigned_inquiries(): void
    {
        $agent = User::factory()->create(['name' => 'Shehroz Malik', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $jenny = User::factory()->create(['name' => 'Jenny', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        DB::table('crm_leads')->insert([
            ['name' => 'Mine', 'destination' => '', 'stage' => 'New Lead', 'value' => 0, 'inquiry_status' => 'assigned', 'assigned_agent_id' => $agent->id, 'handled_by' => null, 'owner' => null, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Jenny assigned', 'destination' => '', 'stage' => 'New Lead', 'value' => 0, 'inquiry_status' => 'assigned', 'assigned_agent_id' => $jenny->id, 'handled_by' => $agent->id, 'owner' => $agent->name, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Handled only', 'destination' => '', 'stage' => 'New Lead', 'value' => 0, 'inquiry_status' => 'new', 'assigned_agent_id' => null, 'handled_by' => $agent->id, 'owner' => null, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Owner only', 'destination' => '', 'stage' => 'New Lead', 'value' => 0, 'inquiry_status' => 'new', 'assigned_agent_id' => null, 'handled_by' => null, 'owner' => $agent->name, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Unassigned', 'destination' => '', 'stage' => 'New Lead', 'value' => 0, 'inquiry_status' => 'new', 'assigned_agent_id' => null, 'handled_by' => null, 'owner' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->actingAs($agent)->getJson('/api/inquiries')
            ->assertOk()
            ->assertJsonPath('period', 'my_assigned')
            ->assertJsonPath('view_mode', 'my_assigned')
            ->assertJsonCount(1, 'leads')
            ->assertJsonPath('leads.0.name', 'Mine');

        $this->actingAs($jenny)->getJson('/api/inquiries')
            ->assertOk()
            ->assertJsonCount(1, 'leads')
            ->assertJsonPath('leads.0.name', 'Jenny assigned');
    }

    public function test_agent_assigned_view_includes_old_active_leads_and_excludes_closed_leads(): void
    {
        Carbon::setTestNow('2026-06-22 12:00:00');
        $agent = User::factory()->create(['name' => 'Assigned Agent', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $other = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);

        $latestId = $this->insertLead('Latest active', now()->subDays(10), $agent->id);
        DB::table('crm_leads')->where('id', $latestId)->update(['last_handled_at' => now()]);
        $this->insertLead('Older active', now()->subMonths(2), $agent->id);
        $closedId = $this->insertLead('Converted lead', now()->subDay(), $agent->id);
        DB::table('crm_leads')->where('id', $closedId)->update(['inquiry_status' => 'converted']);
        $this->insertLead('Other agent lead', now(), $other->id);
        $this->insertLead('Unassigned lead', now());

        $response = $this->actingAs($agent)->getJson('/api/inquiries?period=today')
            ->assertOk()
            ->assertJsonPath('period', 'my_assigned')
            ->assertJsonCount(2, 'leads');

        $this->assertSame(['Latest active', 'Older active'], collect($response->json('leads'))->pluck('name')->all());
    }

    public function test_super_admin_sees_all_inquiries_and_leads(): void
    {
        $superAdmin = User::factory()->create(['role' => 'Super Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $agent = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $this->insertLead('Assigned lead', now(), $agent->id);
        $this->insertLead('Unassigned lead', now());

        $this->actingAs($superAdmin)->getJson('/api/inquiries')
            ->assertOk()->assertJsonCount(2, 'leads')->assertJsonPath('can_assign', true);
        $this->actingAs($superAdmin)->getJson('/api/crm/leads')->assertOk()->assertJsonCount(2);
    }

    public function test_arfa_inquiry_manager_sees_all_and_can_assign(): void
    {
        $arfa = User::factory()->create([
            'name' => 'Arfa Malik',
            'email' => 'arfa.malik@rrtravels.co.uk',
            'role' => 'Agent',
            'inquiry_role' => 'inquiry_manager',
            'subscription' => 'active',
            'must_change_password' => false,
        ]);
        $agent = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('Unassigned for Arfa', now());
        $this->insertLead('Another agent lead', now(), $agent->id);

        $this->actingAs($arfa)->getJson('/api/inquiries')
            ->assertOk()->assertJsonCount(2, 'leads')->assertJsonPath('can_assign', true);
        $this->actingAs($arfa)->getJson('/api/crm/leads')->assertOk()->assertJsonCount(2);
        $this->actingAs($arfa)->patchJson("/api/inquiries/{$leadId}", ['assigned_agent_id' => $agent->id])
            ->assertOk()->assertJsonPath('assigned_agent_id', $agent->id);
    }

    public function test_inquiry_assignment_syncs_whatsapp_inbox_effective_assigned_agent(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $jenny = User::factory()->create(['name' => 'Jenny', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $shehroz = User::factory()->create(['name' => 'Shehroz Malik', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('WhatsApp linked lead', now(), null, $shehroz->id);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'WhatsApp linked lead',
            'phone' => '+92 300 9998888',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
            'lead_id' => $leadId,
            'assigned_to' => $shehroz->id,
        ]);
        DB::table('crm_leads')->where('id', $leadId)->update([
            'whatsapp_conversation_id' => $conversation->id,
            'handled_by' => $shehroz->id,
        ]);

        $this->actingAs($admin)->patchJson("/api/inquiries/{$leadId}", ['assigned_agent_id' => $jenny->id])
            ->assertOk()
            ->assertJsonPath('assigned_agent_id', $jenny->id);
        $this->assertDatabaseHas('whatsapp_conversations', ['id' => $conversation->id, 'assigned_to' => $jenny->id]);

        $this->actingAs($admin)->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonPath('0.id', $conversation->id)
            ->assertJsonPath('0.effective_assigned_to', $jenny->id)
            ->assertJsonPath('0.effective_assigned_agent_name', 'Jenny');
        $this->actingAs($admin)->getJson("/api/whatsapp/conversations/{$conversation->id}/context")
            ->assertOk()
            ->assertJsonPath('assignment.assigned_to', $jenny->id)
            ->assertJsonPath('assignment.assigned_agent_name', 'Jenny')
            ->assertJsonPath('assignment.source', 'lead');
        $this->actingAs($shehroz)->getJson('/api/whatsapp/conversations')->assertOk()->assertJsonCount(0);
        $this->actingAs($jenny)->getJson('/api/whatsapp/conversations')->assertOk()->assertJsonCount(1);

        $this->actingAs($admin)->patchJson("/api/inquiries/{$leadId}", ['assigned_agent_id' => null])
            ->assertOk()
            ->assertJsonPath('assigned_agent_id', null);
        DB::table('crm_leads')->where('id', $leadId)->update(['handled_by' => $shehroz->id]);

        $this->assertDatabaseHas('whatsapp_conversations', ['id' => $conversation->id, 'assigned_to' => null]);
        $this->actingAs($admin)->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonPath('0.effective_assigned_to', null)
            ->assertJsonPath('0.effective_assigned_agent_name', null);
        $this->actingAs($shehroz)->getJson('/api/whatsapp/conversations')->assertOk()->assertJsonCount(0);
    }

    public function test_agent_can_send_document_only_to_assigned_whatsapp_conversation(): void
    {
        Storage::fake('public');
        $messageCounter = 0;
        Http::fake(function ($request) use (&$messageCounter) {
            if (str_ends_with($request->url(), '/media')) {
                return Http::response(['id' => 'media-123'], 200);
            }

            $messageCounter++;

            return Http::response(['messages' => [['id' => 'wamid.doc.'.$messageCounter]]], 200);
        });
        config([
            'services.whatsapp.phone_number_id' => 'phone-id',
            'services.whatsapp.access_token' => 'test-token',
            'services.whatsapp.send_enabled' => true,
        ]);

        $agent = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $other = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('Assigned WhatsApp customer', now(), $agent->id);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Assigned WhatsApp customer',
            'phone' => '+44 7700 900111',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
            'lead_id' => $leadId,
            'assigned_to' => $agent->id,
        ]);

        $this->actingAs($agent)->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonPath('0.effective_assigned_to', $agent->id)
            ->assertJsonPath('0.can_send_media', true);

        $this->actingAs($agent)->post("/api/whatsapp/conversations/{$conversation->id}/messages", [
            'media' => UploadedFile::fake()->create('visa-form.pdf', 80, 'application/pdf'),
            'caption' => 'Visa form',
        ])->assertCreated();
        $this->assertDatabaseHas('whatsapp_messages', [
            'conversation_id' => $conversation->id,
            'message_type' => 'document',
            'created_by' => $agent->id,
            'filename' => 'visa-form.pdf',
        ]);

        DB::table('crm_leads')->where('id', $leadId)->update(['assigned_agent_id' => $other->id]);
        $conversation->update(['assigned_to' => $other->id]);
        $this->actingAs($agent)->post("/api/whatsapp/conversations/{$conversation->id}/messages", [
            'media' => UploadedFile::fake()->create('blocked.pdf', 80, 'application/pdf'),
        ])->assertForbidden();

        $unassigned = WhatsappConversation::create([
            'customer_name' => 'Unassigned',
            'phone' => '+44 7700 900222',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        $this->actingAs($agent)->post("/api/whatsapp/conversations/{$unassigned->id}/messages", [
            'media' => UploadedFile::fake()->create('blocked-unassigned.pdf', 80, 'application/pdf'),
        ])->assertForbidden();
        $this->actingAs($agent)->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonCount(0);

        $this->actingAs($admin)->post("/api/whatsapp/conversations/{$unassigned->id}/messages", [
            'media' => UploadedFile::fake()->create('admin.pdf', 80, 'application/pdf'),
        ])->assertCreated();
    }

    public function test_assigned_agent_and_admin_see_same_effective_whatsapp_customer_name(): void
    {
        $admin = User::factory()->create(['role' => 'Super Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $shehroz = User::factory()->create(['name' => 'Shehroz Malik', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('Raza Ahmed Ch.', now(), $shehroz->id);
        DB::table('crm_leads')->where('id', $leadId)->update(['phone' => '+44 7700 900555']);
        $conversation = WhatsappConversation::create([
            'lead_id' => $leadId,
            'customer_name' => '+447700900555',
            'phone' => '+44 7700 900555',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
            'assigned_to' => $shehroz->id,
        ]);

        $this->actingAs($admin)->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonPath('0.id', $conversation->id)
            ->assertJsonPath('0.customer_name', 'Raza Ahmed Ch.')
            ->assertJsonPath('0.effective_customer_name', 'Raza Ahmed Ch.')
            ->assertJsonPath('0.can_send_media', true);

        $this->actingAs($shehroz)->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonPath('0.id', $conversation->id)
            ->assertJsonPath('0.customer_name', 'Raza Ahmed Ch.')
            ->assertJsonPath('0.effective_customer_name', 'Raza Ahmed Ch.')
            ->assertJsonPath('0.can_send_media', true);
    }

    public function test_agent_whatsapp_inbox_includes_assigned_leads_matched_by_normalized_phone_and_search(): void
    {
        $admin = User::factory()->create(['role' => 'Super Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $jenny = User::factory()->create(['name' => 'Jenny', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $other = User::factory()->create(['name' => 'Other Agent', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);

        $ubrianLeadId = $this->insertLead('UBrian', now(), $jenny->id);
        DB::table('crm_leads')->where('id', $ubrianLeadId)->update([
            'phone' => '+447821097015',
            'normalized_phone' => '447821097015',
        ]);
        $sofiaLeadId = $this->insertLead('Sofia Beauty', now()->subMinute(), $jenny->id);
        DB::table('crm_leads')->where('id', $sofiaLeadId)->update([
            'phone' => '+447907030402',
            'normalized_phone' => '447907030402',
        ]);

        $ubrianConversation = WhatsappConversation::create([
            'customer_name' => '+447821097015',
            'phone' => '+44 7821 097015',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);
        $sofiaConversation = WhatsappConversation::create([
            'customer_name' => '+447907030402',
            'phone' => '+44 7907 030402',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);

        $jennyRows = $this->actingAs($jenny)->getJson('/api/whatsapp/conversations')
            ->assertOk()
            ->assertJsonCount(2)
            ->json();
        $this->assertEqualsCanonicalizing(['UBrian', 'Sofia Beauty'], collect($jennyRows)->pluck('effective_customer_name')->all());
        $this->assertEqualsCanonicalizing([$ubrianConversation->id, $sofiaConversation->id], collect($jennyRows)->pluck('id')->all());

        $this->actingAs($jenny)->getJson('/api/whatsapp/conversations?search=UBrian')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $ubrianConversation->id)
            ->assertJsonPath('0.effective_customer_name', 'UBrian')
            ->assertJsonPath('0.effective_assigned_to', $jenny->id);

        $this->actingAs($jenny)->getJson('/api/whatsapp/conversations?search=447907030402')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $sofiaConversation->id)
            ->assertJsonPath('0.effective_customer_name', 'Sofia Beauty');

        $this->actingAs($admin)->getJson('/api/whatsapp/conversations?search=Sofia%20Beauty')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $sofiaConversation->id);
        $this->actingAs($other)->getJson('/api/whatsapp/conversations?search=UBrian')
            ->assertOk()
            ->assertJsonCount(0);
        $this->actingAs($jenny)->getJson("/api/whatsapp/conversations/{$ubrianConversation->id}/context")
            ->assertOk()
            ->assertJsonPath('display_name', 'UBrian')
            ->assertJsonPath('assignment.assigned_to', $jenny->id)
            ->assertJsonPath('assignment.source', 'lead');
    }

    public function test_assignment_sync_links_missing_whatsapp_conversation_by_phone(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $jenny = User::factory()->create(['name' => 'Jenny', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('UBrian', now());
        DB::table('crm_leads')->where('id', $leadId)->update([
            'phone' => '+447821097015',
            'normalized_phone' => '447821097015',
        ]);
        $conversation = WhatsappConversation::create([
            'customer_name' => '+447821097015',
            'phone' => '+44 7821 097015',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);

        $this->actingAs($admin)->patchJson("/api/inquiries/{$leadId}", ['assigned_agent_id' => $jenny->id])
            ->assertOk()
            ->assertJsonPath('assigned_agent_id', $jenny->id);

        $this->assertDatabaseHas('whatsapp_conversations', [
            'id' => $conversation->id,
            'lead_id' => $leadId,
            'assigned_to' => $jenny->id,
        ]);
        $this->assertDatabaseHas('crm_leads', [
            'id' => $leadId,
            'whatsapp_conversation_id' => $conversation->id,
        ]);
    }

    public function test_whatsapp_composer_source_keeps_agent_attachment_and_paste_controls(): void
    {
        $source = file_get_contents(resource_path('js/app.jsx'));

        $this->assertStringContainsString('onPaste={handleComposerPaste}', $source);
        $this->assertStringContainsString('sendMediaFile(file', $source);
        $this->assertStringContainsString('selected?.can_send_media', $source);
        $this->assertStringContainsString('mediaInputRef.current?.click()', $source);
        $this->assertStringContainsString('visibleConversations.length === 0) return null', $source);
        $this->assertStringContainsString('encodeURIComponent(searchTerm.trim())', $source);
    }

    public function test_whatsapp_profile_name_syncs_weak_conversation_lead_and_customer_names(): void
    {
        $customerId = DB::table('crm_customers')->insertGetId([
            'name' => '+447700900333',
            'phone' => '+44 7700 900333',
            'customer_type' => 'Individual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $leadId = $this->insertLead('+447700900333', now());
        DB::table('crm_leads')->where('id', $leadId)->update(['phone' => '+44 7700 900333', 'customer_id' => $customerId]);
        $conversation = WhatsappConversation::create([
            'customer_id' => $customerId,
            'lead_id' => $leadId,
            'customer_name' => '+447700900333',
            'phone' => '+44 7700 900333',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.name.1',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello',
            'status' => 'received',
            'customer_number' => '+447700900333',
            'payload' => ['contacts' => [['wa_id' => '447700900333', 'profile' => ['name' => 'Jenny WhatsApp']]]],
            'whatsapp_timestamp' => now(),
        ]);

        $this->artisan('whatsapp:sync-contact-names')->assertSuccessful();

        $this->assertDatabaseHas('whatsapp_conversations', ['id' => $conversation->id, 'customer_name' => 'Jenny WhatsApp', 'name_source' => 'meta_history']);
        $this->assertDatabaseHas('crm_leads', ['id' => $leadId, 'name' => 'Jenny WhatsApp', 'name_source' => 'meta_history']);
        $this->assertDatabaseHas('crm_customers', ['id' => $customerId, 'name' => 'Jenny WhatsApp', 'name_source' => 'meta_history']);
    }

    public function test_manual_crm_name_is_not_overwritten_by_whatsapp_profile_name(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Manual CRM Name',
            'name_source' => 'manual',
            'phone' => '+44 7700 900444',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
        ]);

        $this->actingAs($admin)->patchJson("/api/whatsapp/conversations/{$conversation->id}", [
            'customer_name' => 'Manual CRM Name',
        ])->assertOk();

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.name.2',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hello',
            'status' => 'received',
            'customer_number' => '+447700900444',
            'payload' => ['contacts' => [['wa_id' => '447700900444', 'profile' => ['name' => 'WhatsApp App Name']]]],
            'whatsapp_timestamp' => now(),
        ]);

        $this->artisan('whatsapp:sync-contact-names')->assertSuccessful();

        $this->assertDatabaseHas('whatsapp_conversations', [
            'id' => $conversation->id,
            'customer_name' => 'Manual CRM Name',
            'name_source' => 'manual',
        ]);
    }

    public function test_follow_up_lifecycle_assignment_whatsapp_overdue_booking_and_closed(): void
    {
        Carbon::setTestNow('2026-06-23 10:00:00');
        $superAdmin = User::factory()->create(['role' => 'Super Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $agentA = User::factory()->create(['name' => 'Agent A', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $agentB = User::factory()->create(['name' => 'Agent B', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('Meta WhatsApp lead', now()->subMonths(2));

        $this->actingAs($superAdmin)->patchJson("/api/inquiries/{$leadId}", ['assigned_agent_id' => $agentA->id])
            ->assertOk()
            ->assertJsonPath('assigned_agent_id', $agentA->id)
            ->assertJsonPath('follow_up_status', 'pending');

        $this->assertDatabaseHas('crm_leads', [
            'id' => $leadId,
            'assigned_agent_id' => $agentA->id,
            'assigned_by' => $superAdmin->id,
            'inquiry_status' => 'assigned',
            'follow_up_status' => 'pending',
        ]);
        $this->assertNotNull(DB::table('crm_leads')->where('id', $leadId)->value('assigned_at'));
        $this->assertNotNull(DB::table('crm_leads')->where('id', $leadId)->value('follow_up_due_at'));

        $this->actingAs($agentA)->getJson('/api/inquiries?period=today')
            ->assertOk()
            ->assertJsonPath('period', 'my_assigned')
            ->assertJsonCount(1, 'leads')
            ->assertJsonPath('leads.0.id', $leadId);
        $this->actingAs($agentB)->getJson('/api/inquiries?period=all')
            ->assertOk()
            ->assertJsonCount(0, 'leads');

        $conversation = WhatsappConversation::create([
            'customer_name' => 'Meta WhatsApp lead',
            'phone' => '+92 300 2223333',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
            'lead_id' => $leadId,
        ]);
        DB::table('crm_leads')->where('id', $leadId)->update(['whatsapp_conversation_id' => $conversation->id]);

        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.agent.1',
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'Hello from Agent A',
            'status' => 'sent',
            'created_by' => $agentA->id,
            'whatsapp_timestamp' => now(),
            'sent_at' => now(),
        ]);
        app(LeadInquiryService::class)->refreshLeadFollowUp($leadId);
        $this->assertDatabaseHas('crm_leads', [
            'id' => $leadId,
            'follow_up_status' => 'waiting_customer',
            'follow_up_count' => 1,
        ]);

        Carbon::setTestNow('2026-06-23 11:00:00');
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.customer.1',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Please share package',
            'status' => 'received',
            'customer_number' => '+923002223333',
            'whatsapp_timestamp' => now(),
        ]);
        app(LeadInquiryService::class)->syncWhatsappInbound($conversation->fresh(), 'Please share package', ['timestamp' => now()->timestamp]);
        $this->assertDatabaseHas('crm_leads', ['id' => $leadId, 'follow_up_status' => 'agent_reply_pending', 'latest_message' => 'Please share package']);
        $this->assertSame(1, DB::table('crm_leads')->where('id', $leadId)->count());

        Carbon::setTestNow('2026-06-24 10:01:00');
        $this->artisan('inquiries:refresh-followups')->assertSuccessful();
        $this->assertDatabaseHas('crm_leads', ['id' => $leadId, 'follow_up_status' => 'overdue']);

        $this->actingAs($agentA)->postJson("/api/inquiries/{$leadId}/notes", ['note' => 'Customer asked for hotel options.'])
            ->assertOk();
        $this->assertDatabaseHas('lead_notes', ['lead_id' => $leadId, 'user_id' => $agentA->id, 'note' => 'Customer asked for hotel options.']);

        $bookingId = DB::table('bookings')->insertGetId([
            'booking_no' => 'RR-9001',
            'customer_name' => 'Meta WhatsApp lead',
            'package_title' => 'Umrah',
            'destination' => 'Makkah',
            'departure_date' => now()->addMonth()->toDateString(),
            'pax' => 1,
            'status' => 'Confirmed',
            'total_amount' => 1000,
            'paid_amount' => 0,
            'lead_id' => $leadId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(LeadInquiryService::class)->markConvertedFromBooking((object) ['id' => $bookingId, 'lead_id' => $leadId]);
        app(LeadInquiryService::class)->refreshLeadFollowUp($leadId);
        $this->assertDatabaseHas('crm_leads', ['id' => $leadId, 'follow_up_status' => 'converted', 'booking_id' => $bookingId]);

        $this->actingAs($agentA)->postJson("/api/inquiries/{$leadId}/close", ['close_status' => 'lost'])
            ->assertUnprocessable();
        $this->actingAs($agentA)->postJson("/api/inquiries/{$leadId}/close", ['close_status' => 'not_interested', 'reason' => 'Customer is not travelling now.'])
            ->assertOk()
            ->assertJsonPath('close_status', 'not_interested')
            ->assertJsonPath('follow_up_status', 'closed');
        $this->actingAs($superAdmin)->getJson('/api/inquiries/follow-ups?status=pending')
            ->assertOk()
            ->assertJsonCount(0, 'leads');
        $this->actingAs($superAdmin)->getJson('/api/inquiries/follow-ups?status=closed')
            ->assertOk()
            ->assertJsonPath('stats.total_assigned', 1)
            ->assertJsonPath('stats.closed_lost', 1)
            ->assertJsonPath('leads.0.close_status', 'not_interested');
    }

    public function test_arfa_sees_all_followups_and_can_reassign_but_not_delete(): void
    {
        $arfa = User::factory()->create([
            'name' => 'Arfa Malik',
            'role' => 'Agent',
            'inquiry_role' => 'inquiry_manager',
            'subscription' => 'active',
            'must_change_password' => false,
        ]);
        $agentA = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $agentB = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('Follow-up for Arfa', now(), $agentA->id);
        DB::table('crm_leads')->where('id', $leadId)->update([
            'inquiry_status' => 'assigned',
            'follow_up_status' => 'pending',
            'follow_up_due_at' => now()->addHour(),
        ]);

        $this->actingAs($arfa)->getJson('/api/inquiries/follow-ups?status=pending')
            ->assertOk()
            ->assertJsonCount(1, 'leads')
            ->assertJsonPath('leads.0.id', $leadId);
        $this->actingAs($arfa)->patchJson("/api/inquiries/{$leadId}", ['assigned_agent_id' => $agentB->id])
            ->assertOk()
            ->assertJsonPath('assigned_agent_id', $agentB->id);
        $this->actingAs($arfa)->deleteJson("/api/crm/leads/{$leadId}")->assertForbidden();
    }

    public function test_normal_agent_direct_apis_only_return_explicitly_assigned_leads_and_block_assignment(): void
    {
        $agent = User::factory()->create(['name' => 'John Agent', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $other = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $assignedId = $this->insertLead('Assigned to John', now(), $agent->id);
        $handledId = $this->insertLead('Handled by John', now(), null, $agent->id);
        $ownerId = $this->insertLead('Owner John', now());
        DB::table('crm_leads')->where('id', $ownerId)->update(['owner' => $agent->name]);
        $this->insertLead('Assigned elsewhere', now(), $other->id);
        $this->insertLead('Unassigned', now());

        $this->actingAs($agent)->getJson('/api/inquiries')
            ->assertOk()->assertJsonCount(1, 'leads')->assertJsonPath('can_assign', false)->assertJsonCount(0, 'agents');
        $this->actingAs($agent)->getJson('/api/crm/leads')->assertOk()->assertJsonCount(1);
        $this->actingAs($agent)->patchJson("/api/inquiries/{$assignedId}", ['assigned_agent_id' => $other->id])->assertForbidden();
        $this->actingAs($agent)->patchJson('/api/crm/leads/'.$this->insertLead('Forbidden lead', now(), $other->id), ['notes' => 'No access'])->assertForbidden();
        $this->actingAs($agent)->patchJson("/api/crm/leads/{$handledId}", ['notes' => 'Handled update'])->assertForbidden();
        $this->actingAs($agent)->patchJson("/api/crm/leads/{$ownerId}", ['notes' => 'Owner update'])->assertForbidden();
    }

    public function test_marking_conversation_handled_does_not_auto_assign_unassigned_lead(): void
    {
        $agent = User::factory()->create(['name' => 'Shehroz Malik', 'role' => 'Agent', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('Unassigned WhatsApp lead', now());
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Unassigned WhatsApp lead',
            'phone' => '+92 300 1112222',
            'status' => 'Open',
            'priority' => 'Normal',
            'unread_count' => 0,
            'lead_id' => $leadId,
        ]);

        app(LeadInquiryService::class)->markConversationHandled($conversation, $agent->id, true);

        $this->assertDatabaseHas('crm_leads', [
            'id' => $leadId,
            'assigned_agent_id' => null,
            'handled_by' => $agent->id,
            'inquiry_status' => 'contacted',
        ]);
        $this->actingAs($agent)->getJson('/api/inquiries')
            ->assertOk()
            ->assertJsonCount(0, 'leads');
    }

    public function test_permanent_lead_delete_remains_super_admin_only(): void
    {
        $arfa = User::factory()->create([
            'name' => 'Arfa Malik', 'role' => 'Agent', 'inquiry_role' => 'inquiry_manager',
            'subscription' => 'active', 'must_change_password' => false,
        ]);
        $superAdmin = User::factory()->create(['role' => 'Super Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $leadId = $this->insertLead('Delete protected', now());

        $this->actingAs($arfa)->deleteJson("/api/crm/leads/{$leadId}")->assertForbidden();
        $this->actingAs($superAdmin)->deleteJson("/api/crm/leads/{$leadId}")->assertOk();
        $this->assertDatabaseMissing('crm_leads', ['id' => $leadId]);
    }

    public function test_inquiries_default_to_today_and_support_all_period_filters(): void
    {
        Carbon::setTestNow('2026-06-21 12:00:00');
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $this->insertLead('Today lead', now());
        $this->insertLead('Yesterday lead', now()->subDay());
        $this->insertLead('Recent lead', now()->subDays(3));
        $this->insertLead('Older lead', now()->subDays(10));

        $this->actingAs($admin)->getJson('/api/inquiries')
            ->assertOk()->assertJsonPath('period', 'today')->assertJsonCount(1, 'leads')->assertJsonPath('leads.0.name', 'Today lead');
        $this->getJson('/api/inquiries?period=yesterday')
            ->assertOk()->assertJsonCount(1, 'leads')->assertJsonPath('leads.0.name', 'Yesterday lead');
        $this->getJson('/api/inquiries?period=last_7_days')
            ->assertOk()->assertJsonCount(3, 'leads')->assertJsonPath('stats.new', 3);
        $this->getJson('/api/inquiries?period=older&q=Older')
            ->assertOk()->assertJsonCount(1, 'leads')->assertJsonPath('leads.0.name', 'Older lead');
        $this->getJson('/api/inquiries?period=all')
            ->assertOk()->assertJsonCount(4, 'leads')->assertJsonPath('stats.new', 4);
    }

    public function test_whatsapp_lead_backfill_is_dry_run_safe_and_idempotent(): void
    {
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Backfill Customer', 'phone' => '+92 311 5556677',
            'status' => 'Open', 'priority' => 'Normal', 'unread_count' => 0,
        ]);
        WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'whatsapp_message_id' => 'wamid.backfill.1',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need Dubai package',
            'status' => 'received',
            'customer_number' => '+923115556677',
            'whatsapp_timestamp' => now()->subHour(),
        ]);

        $this->artisan('leads:backfill-whatsapp --dry-run')
            ->expectsOutputToContain('Inbound conversations without linked lead: 1')
            ->assertSuccessful();
        $this->assertDatabaseCount('crm_leads', 0);

        $this->artisan('leads:backfill-whatsapp')->assertSuccessful();
        $this->artisan('leads:backfill-whatsapp')->assertSuccessful();

        $this->assertDatabaseCount('crm_leads', 1);
        $this->assertNotNull($conversation->fresh()->lead_id);
        $this->assertDatabaseHas('crm_leads', [
            'normalized_phone' => '923115556677',
            'first_message' => 'Need Dubai package',
            'latest_message' => 'Need Dubai package',
        ]);
    }

    public function test_inquiries_show_whatsapp_caption_or_friendly_media_label(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'must_change_password' => false]);
        $photoConversation = WhatsappConversation::create([
            'customer_name' => 'Photo Customer', 'phone' => '+44 7700 900001',
            'status' => 'Open', 'priority' => 'Normal', 'unread_count' => 0,
        ]);
        $audioConversation = WhatsappConversation::create([
            'customer_name' => 'Audio Customer', 'phone' => '+44 7700 900002',
            'status' => 'Open', 'priority' => 'Normal', 'unread_count' => 0,
        ]);

        foreach ([[$photoConversation, 'image', 'Passport copy'], [$audioConversation, 'unsupported', null]] as [$conversation, $type, $caption]) {
            $leadId = DB::table('crm_leads')->insertGetId([
                'name' => $conversation->customer_name, 'destination' => '', 'stage' => 'New Lead', 'source' => 'whatsapp',
                'value' => 0, 'inquiry_status' => 'new',
                'phone' => $conversation->phone,
                'normalized_phone' => preg_replace('/\D+/', '', $conversation->phone),
                'whatsapp_conversation_id' => $type === 'image' ? $conversation->id : null,
                'latest_message' => '[unsupported]', 'first_inquiry_at' => now(), 'last_message_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $conversation->update(['lead_id' => $leadId]);
            WhatsappMessage::create([
                'conversation_id' => $conversation->id, 'direction' => 'inbound', 'message_type' => $type,
                'body' => '[unsupported]', 'caption' => $caption, 'status' => 'received',
                'customer_number' => $conversation->phone,
                'payload' => $type === 'image'
                    ? ['message' => ['type' => $type, $type => array_filter(['caption' => $caption])]]
                    : ['entry' => [['changes' => [['value' => ['messages' => [['type' => 'voice', 'audio' => ['id' => 'media-1']]]]]]]]],
                'whatsapp_timestamp' => now(),
            ]);
        }

        $response = $this->actingAs($admin)->getJson('/api/inquiries?period=today')->assertOk();
        $messages = collect($response->json('leads'))->pluck('latest_message', 'name');
        $this->assertSame('Passport copy', $messages['Photo Customer']);
        $this->assertSame('[Audio]', $messages['Audio Customer']);
    }

    private function insertLead(string $name, Carbon $date, ?int $assignedAgentId = null, ?int $handledBy = null): int
    {
        return DB::table('crm_leads')->insertGetId([
            'name' => $name,
            'destination' => '',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'value' => 0,
            'inquiry_status' => 'new',
            'assigned_agent_id' => $assignedAgentId,
            'handled_by' => $handledBy,
            'first_inquiry_at' => $date,
            'last_message_at' => $date,
            'created_at' => $date,
            'updated_at' => $date,
        ]);
    }
}
