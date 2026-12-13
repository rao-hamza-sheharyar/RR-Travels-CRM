<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleSheetInquirySyncTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_live_sheet_command_imports_and_updates_meta_leads_without_duplicates(): void
    {
        Carbon::setTestNow('2026-06-24 15:08:00');
        config()->set('services.google_sheet_leads.csv_url', 'https://docs.google.com/spreadsheets/d/sheet-id/export?format=csv&gid=0');
        config()->set('services.google_sheet_leads.source', 'meta_lead_form');
        Http::fake(['docs.google.com/*' => Http::response(
            "Lead ID,Created Time,Full Name,Phone Number,Email,Country,Message\nmeta-100,2026-06-20 10:00:00,Sara Khan,+447700900123,sara@example.com,Turkey,Need a family package\n",
            200,
            ['Content-Type' => 'text/csv'],
        )]);

        $this->artisan('inquiries:sync-google-sheet')->assertSuccessful();
        $this->artisan('inquiries:sync-google-sheet')->assertSuccessful();

        $this->assertDatabaseCount('crm_leads', 1);
        $this->assertDatabaseHas('crm_leads', [
            'source' => 'meta_lead_form',
            'source_record_id' => 'meta-100',
            'name' => 'Sara Khan',
            'interest' => 'Turkey',
            'first_inquiry_at' => '2026-06-20 10:00:00',
        ]);
        $this->assertSame('2026-06-20 10:00:00', DB::table('crm_leads')->value('first_inquiry_at'));
        $this->assertSame('2026-06-24 15:08:00', DB::table('crm_leads')->value('imported_at'));
    }

    public function test_sheet_dates_drive_today_yesterday_and_old_filters_not_import_time(): void
    {
        Carbon::setTestNow('2026-06-24 15:08:00');
        config()->set('services.google_sheet_leads.csv_url', 'https://docs.google.com/spreadsheets/d/sheet-id/export?format=csv&gid=0');
        config()->set('services.google_sheet_leads.source', 'google_sheet');
        Http::fake(['docs.google.com/*' => Http::response(
            "Lead ID,Created Time,Full Name,Phone Number,Country\n".
            "old-1,2026-06-01 10:00:00,Old Lead,+447700900001,Turkey\n".
            "today-1,2026-06-24 09:30:00,Today Lead,+447700900002,Dubai\n".
            "yesterday-1,2026-06-23 21:00:00,Yesterday Lead,+447700900003,Umrah\n".
            "missing-1,,Missing Date,+447700900004,Visa\n",
            200,
        )]);

        $this->artisan('inquiries:sync-google-sheet')->assertSuccessful();
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)->getJson('/api/inquiries?period=today')
            ->assertOk()
            ->assertJsonPath('stats.today_imported', 0)
            ->assertJsonPath('leads.0.name', 'Today Lead');

        $this->actingAs($admin)->getJson('/api/inquiries?period=yesterday')
            ->assertOk()
            ->assertJsonPath('stats.today_imported', 0)
            ->assertJsonPath('leads.0.name', 'Yesterday Lead');

        $olderNames = collect($this->actingAs($admin)->getJson('/api/inquiries?period=older')->assertOk()->json('leads'))->pluck('name');
        $this->assertTrue($olderNames->contains('Old Lead'));
        $this->assertTrue($olderNames->contains('Missing Date'));
        $this->assertSame('2026-06-16 00:00:00', DB::table('crm_leads')->where('source_record_id', 'missing-1')->value('first_inquiry_at'));
    }

    public function test_duplicate_sheet_sync_preserves_original_first_inquiry_at(): void
    {
        Carbon::setTestNow('2026-06-24 15:08:00');
        config()->set('services.google_sheet_leads.csv_url', 'https://docs.google.com/spreadsheets/d/sheet-id/export?format=csv&gid=0');
        Http::fakeSequence()
            ->push("Lead ID,Created Time,Full Name,Phone Number\nsame-1,2026-06-20 10:00:00,Sara,+447700900123\n", 200)
            ->push("Lead ID,Created Time,Full Name,Phone Number,Message\nsame-1,2026-06-24 15:08:00,Sara,+447700900123,Updated\n", 200);

        $this->artisan('inquiries:sync-google-sheet --source=google_sheet')->assertSuccessful();
        $this->artisan('inquiries:sync-google-sheet --source=google_sheet')->assertSuccessful();

        $this->assertSame('2026-06-20 10:00:00', DB::table('crm_leads')->where('source_record_id', 'same-1')->value('first_inquiry_at'));
        $this->assertSame(1, DB::table('crm_leads')->count());
    }

    public function test_google_sheet_cross_source_duplicate_preserves_existing_source_record_id(): void
    {
        Carbon::setTestNow('2026-06-24 15:08:00');

        DB::table('crm_leads')->insert([
            'name' => 'Meta Existing Lead',
            'phone' => '+447700900555',
            'normalized_phone' => '447700900555',
            'email' => 'collision@example.com',
            'source' => 'meta_ads',
            'source_record_id' => 'meta-100',
            'source_badges' => json_encode(['meta_ads']),
            'destination' => 'Gambia',
            'stage' => 'New Lead',
            'inquiry_status' => 'new',
            'first_inquiry_at' => '2026-06-20 10:00:00',
            'created_at' => '2026-06-20 10:00:00',
            'updated_at' => '2026-06-20 10:00:00',
        ]);

        $file = tempnam(sys_get_temp_dir(), 'google-sheet-cross-source-').'.csv';
        file_put_contents($file, "Inquiry Assigned Date,Lead ID,Client Name,Client Information,Email,Country,Remarks,Status\n".
            "24/06/2026,sheet-200,Sheet Same Phone,+447700900555,collision@example.com,Dubai,Updated from sheet,Qualified\n");

        try {
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])->assertSuccessful();
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])->assertSuccessful();

            $this->assertSame(1, DB::table('crm_leads')->count());

            $lead = DB::table('crm_leads')->first();
            $this->assertSame('meta_ads', $lead->source);
            $this->assertSame('meta-100', $lead->source_record_id);
            $this->assertSame('Updated from sheet', $lead->latest_message);

            $badges = json_decode((string) $lead->source_badges, true);
            $this->assertContains('meta_ads', $badges);
            $this->assertContains('google_sheet', $badges);
            $this->assertDatabaseMissing('crm_leads', ['source' => 'google_sheet', 'source_record_id' => 'sheet-200']);
        } finally {
            @unlink($file);
        }
    }

    public function test_time_only_sheet_column_does_not_mark_old_rows_as_today(): void
    {
        Carbon::setTestNow('2026-06-24 23:27:03');
        config()->set('services.google_sheet_leads.csv_url', 'https://docs.google.com/spreadsheets/d/sheet-id/export?format=csv&gid=0');
        Http::fake(['docs.google.com/*' => Http::response(
            "Lead ID,Time,Full Name,Phone Number\n".
            "time-only-1,23:27:03,Old Sheet Lead,+447700900124\n",
            200,
        )]);

        $this->artisan('inquiries:sync-google-sheet --source=google_sheet')->assertSuccessful();

        $this->assertSame('2026-06-16 00:00:00', DB::table('crm_leads')->where('source_record_id', 'time-only-1')->value('first_inquiry_at'));
        $this->assertSame(0, DB::table('crm_leads')->whereDate('first_inquiry_at', today())->count());
    }

    public function test_no_source_date_sheet_row_does_not_count_in_today_after_import(): void
    {
        Carbon::setTestNow('2026-06-25 00:30:06');
        config()->set('services.google_sheet_leads.csv_url', 'https://docs.google.com/spreadsheets/d/sheet-id/export?format=csv&gid=0');
        Http::fake(['docs.google.com/*' => Http::response(
            "Lead ID,Full Name,Phone Number,Country\n".
            "missing-date-1,Old Sheet Lead,+447700900125,Turkey\n",
            200,
        )]);

        $this->artisan('inquiries:sync-google-sheet --source=google_sheet')->assertSuccessful();

        $this->assertSame('2026-06-17 00:00:00', DB::table('crm_leads')->where('source_record_id', 'missing-date-1')->value('first_inquiry_at'));
        $this->assertSame(0, DB::table('crm_leads')->whereDate('first_inquiry_at', today())->count());
        $this->assertNotEmpty(DB::table('crm_leads')->where('source_record_id', 'missing-date-1')->value('source_payload'));
    }

    public function test_google_csv_reimport_never_overwrites_existing_first_inquiry_at_with_current_time(): void
    {
        Carbon::setTestNow('2026-06-25 00:30:06');
        $file = tempnam(sys_get_temp_dir(), 'google-sheet-leads-').'.csv';
        file_put_contents($file, "Lead ID,Time,Full Name,Phone Number\nsame-old-1,00:30:06,Old Sheet Lead,+447700900126\n");

        try {
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])->assertSuccessful();
            $this->assertSame('2026-06-17 00:00:00', DB::table('crm_leads')->where('source_record_id', 'same-old-1')->value('first_inquiry_at'));

            DB::table('crm_leads')->where('source_record_id', 'same-old-1')->update(['first_inquiry_at' => '2026-06-23 22:49:12']);

            Carbon::setTestNow('2026-06-25 01:15:00');
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])->assertSuccessful();

            $this->assertSame('2026-06-23 22:49:12', DB::table('crm_leads')->where('source_record_id', 'same-old-1')->value('first_inquiry_at'));
            $this->assertSame(0, DB::table('crm_leads')->whereDate('first_inquiry_at', today())->count());
        } finally {
            @unlink($file);
        }
    }

    public function test_google_csv_import_handles_date_carry_forward_sheet_format(): void
    {
        Carbon::setTestNow('2026-06-26 10:40:00');
        $file = tempnam(sys_get_temp_dir(), 'google-sheet-carry-forward-').'.csv';
        file_put_contents($file, implode("\n", [
            'Inquiry Assigned Date,Client Name,Client Information,Remarks,,,,,,Status',
            '25/06/2026,,,,,,,,,',
            ', Ibrahim Madah Alhassan,4407845231991,i have suggest some options and waiting for the response,,,,,,Qualified',
            ',Nash Kudjo,447931158855,"i have suggest some options...",,,,,,Not Qualified',
            '26/06/2026,,,,,,,,,',
            ',Collin Madziba,447958621132,,,,,,,Qualified',
            ',Entsar Sininnat,447988909107,,,,,,,Qualified',
            '21/01/2026,John LILLYMAN,"Gambia,p:+447971840190","dealing with client...",,,,,,Qualified',
        ]));

        try {
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])
                ->expectsOutput('csv_rows_total: 7')
                ->expectsOutput('date_header_rows: 2')
                ->expectsOutput('lead_rows_detected: 5')
                ->assertSuccessful();

            $this->assertDatabaseHas('crm_leads', [
                'source' => 'google_sheet',
                'name' => 'Collin Madziba',
                'phone' => '447958621132',
                'lead_received_at' => '2026-06-26 00:00:00',
                'first_inquiry_at' => '2026-06-26 00:00:00',
                'inquiry_status' => 'new',
            ]);
            $this->assertDatabaseHas('crm_leads', [
                'name' => 'Nash Kudjo',
                'phone' => '447931158855',
                'lead_received_at' => '2026-06-25 00:00:00',
                'inquiry_status' => 'invalid',
            ]);
            $this->assertDatabaseHas('crm_leads', [
                'name' => 'John LILLYMAN',
                'phone' => '+447971840190',
                'destination' => 'Gambia',
                'notes' => 'dealing with client...',
                'lead_received_at' => '2026-01-21 00:00:00',
            ]);
            $this->assertSame(5, DB::table('crm_leads')->count());
        } finally {
            @unlink($file);
        }
    }

    public function test_google_csv_rejects_malformed_short_year_date_without_crashing(): void
    {
        Carbon::setTestNow('2026-06-26 10:40:00');
        $file = tempnam(sys_get_temp_dir(), 'google-sheet-invalid-date-').'.csv';
        file_put_contents($file, implode("\n", [
            'Inquiry Assigned Date,Client Name,Client Information,Remarks,,,,,,Status',
            '04/03/0206,,,,,,,,,',
            ',Deogratius,P+447413869080,,,,,,,Qualified',
            '26/06/2026,,,,,,,,,',
            ',Collin Madziba,447958621132,,,,,,,Qualified',
        ]));

        try {
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])
                ->expectsOutput('csv_rows_total: 4')
                ->expectsOutput('invalid_date_rows: 1')
                ->expectsOutput('lead_rows_detected: 1')
                ->expectsOutput('skipped_missing_date: 1')
                ->expectsOutput('skipped_invalid_date: 1')
                ->assertSuccessful();

            $this->assertDatabaseMissing('crm_leads', ['name' => 'Deogratius']);
            $this->assertDatabaseHas('crm_leads', [
                'source' => 'google_sheet',
                'name' => 'Collin Madziba',
                'phone' => '447958621132',
                'lead_received_at' => '2026-06-26 00:00:00',
                'last_message_at' => '2026-06-26 00:00:00',
            ]);
            $this->assertSame(0, DB::table('crm_leads')->where('lead_received_at', '<', '2020-01-01 00:00:00')->count());
        } finally {
            @unlink($file);
        }
    }

    public function test_google_csv_accepts_safe_two_digit_year_as_20xx(): void
    {
        Carbon::setTestNow('2026-06-26 10:40:00');
        $file = tempnam(sys_get_temp_dir(), 'google-sheet-two-digit-year-').'.csv';
        file_put_contents($file, implode("\n", [
            'Inquiry Assigned Date,Client Name,Client Information,Remarks,,,,,,Status',
            '26/06/26,,,,,,,,,',
            ',Entsar Sininnat,447988909107,,,,,,,Qualified',
        ]));

        try {
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])
                ->expectsOutput('date_header_rows: 1')
                ->expectsOutput('lead_rows_detected: 1')
                ->assertSuccessful();

            $this->assertDatabaseHas('crm_leads', [
                'source' => 'google_sheet',
                'name' => 'Entsar Sininnat',
                'phone' => '447988909107',
                'lead_received_at' => '2026-06-26 00:00:00',
                'first_inquiry_at' => '2026-06-26 00:00:00',
            ]);
        } finally {
            @unlink($file);
        }
    }

    public function test_google_csv_duplicate_stable_source_record_updates_existing_row(): void
    {
        Carbon::setTestNow('2026-06-26 10:40:00');
        $file = tempnam(sys_get_temp_dir(), 'google-sheet-duplicate-').'.csv';
        file_put_contents($file, implode("\n", [
            'Inquiry Assigned Date,Client Name,Client Information,Remarks,,,,,,Status',
            '26/06/2026,,,,,,,,,',
            ',Collin Madziba,447958621132,first remark,,,,,,Qualified',
        ]));

        try {
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])->assertSuccessful();
            $this->artisan('inquiries:import-google-csv', ['file' => $file, '--source' => 'google_sheet'])->assertSuccessful();

            $this->assertSame(1, DB::table('crm_leads')->count());
            $this->assertTrue(DB::table('crm_leads')->where('latest_message', 'first remark')->exists());
        } finally {
            @unlink($file);
        }
    }

    public function test_lead_control_no_longer_counts_google_sheet_rows_as_meta_ads(): void
    {
        Carbon::setTestNow('2026-06-26 12:00:00');
        DB::table('crm_leads')->insert([
            'name' => 'Collin Madziba',
            'phone' => '447958621132',
            'source' => 'google_sheet',
            'source_record_id' => 'lead-received-today',
            'inquiry_status' => 'new',
            'stage' => 'New Lead',
            'lead_received_at' => '2026-06-26 00:00:00',
            'first_inquiry_at' => '2026-06-20 00:00:00',
            'created_at' => '2026-06-20 00:00:00',
            'updated_at' => now(),
        ]);
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);

        $this->actingAs($admin)->getJson('/api/inquiries?period=today&source=all_separated')
            ->assertOk()
            ->assertJsonPath('stats.today_imported', 0)
            ->assertJsonCount(0, 'leads');

        $this->actingAs($admin)->getJson('/api/inquiries?period=today&source=legacy_archive')
            ->assertOk()
            ->assertJsonPath('leads.0.name', 'Collin Madziba');
    }

    public function test_meta_ads_sheet_import_imports_configured_tabs_as_unassigned_meta_ads_leads(): void
    {
        Carbon::setTestNow('2026-06-26 12:00:00');
        config()->set('meta_ads_sheets.sheet_id', 'sheet-id');
        config()->set('meta_ads_sheets.tabs', ['HARARE' => '0', 'Lagos Leads' => '833684341']);
        config()->set('meta_ads_sheets.service_account_json', null);
        Http::fake([
            'docs.google.com/*gid=0' => Http::response("id,created_time,full_name,phone_number,email,campaign_name,platform\nlead-1,2026-06-26 09:15:00,Harare Customer,+447700900200,h@example.com,Harare Campaign,facebook\n", 200, ['Content-Type' => 'text/csv']),
            'docs.google.com/*gid=833684341' => Http::response("id,created_time,customer_name,whatsapp,email,form_name,platform\nlead-2,2026-06-25 14:00:00,Lagos Customer,+447700900201,l@example.com,Lagos Form,instagram\n", 200, ['Content-Type' => 'text/csv']),
        ]);

        $this->artisan('inquiries:import-meta-ads-sheets')
            ->expectsOutput('tabs_processed: 2')
            ->expectsOutput('leads_detected: 2')
            ->expectsOutput('imported_new: 2')
            ->assertSuccessful();

        $this->assertDatabaseHas('crm_leads', [
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:HARARE:lead-1',
            'name' => 'Harare Customer',
            'phone' => '+447700900200',
            'assigned_agent_id' => null,
            'lead_received_at' => '2026-06-26 09:15:00',
        ]);
        $this->assertDatabaseHas('crm_leads', [
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:Lagos Leads:lead-2',
            'name' => 'Lagos Customer',
            'phone' => '+447700900201',
        ]);

        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $this->actingAs($admin)->getJson('/api/inquiries?period=today&source=meta_ads')
            ->assertOk()
            ->assertJsonPath('stats.today_meta_ads', 1)
            ->assertJsonPath('leads.0.name', 'Harare Customer');
    }

    public function test_meta_ads_sheet_import_updates_existing_raw_lead_without_duplicate(): void
    {
        Carbon::setTestNow('2026-06-26 12:00:00');
        config()->set('meta_ads_sheets.sheet_id', 'sheet-id');
        config()->set('meta_ads_sheets.tabs', ['HARARE' => '0']);
        config()->set('meta_ads_sheets.service_account_json', null);
        Http::fake(['docs.google.com/*' => Http::response("id,created_time,full_name,phone_number,campaign_name,platform\nlead-1,2026-06-26 09:15:00,Updated Customer,+447700900200,Updated Campaign,facebook\n", 200)]);

        $this->artisan('inquiries:import-meta-ads-sheets')->assertSuccessful();
        $this->artisan('inquiries:import-meta-ads-sheets')
            ->expectsOutput('updated_existing: 1')
            ->assertSuccessful();

        $this->assertSame(1, DB::table('crm_leads')->where('source', 'meta_ads')->count());
        $this->assertDatabaseHas('crm_leads', [
            'source' => 'meta_ads',
            'source_record_id' => 'meta_ads:HARARE:lead-1',
            'name' => 'Updated Customer',
        ]);
    }

    public function test_meta_ads_sheet_import_detects_google_login_html(): void
    {
        config()->set('meta_ads_sheets.sheet_id', 'sheet-id');
        config()->set('meta_ads_sheets.tabs', ['HARARE' => '0']);
        config()->set('meta_ads_sheets.service_account_json', null);
        Http::fake(['docs.google.com/*' => Http::response('<!doctype html><html><body>ServiceLogin</body></html>', 200, ['Content-Type' => 'text/html'])]);

        $this->artisan('inquiries:import-meta-ads-sheets')
            ->expectsOutput('errors: 1')
            ->assertFailed();
    }

    public function test_lead_control_live_metrics_use_visible_whatsapp_and_meta_ads_scope(): void
    {
        Carbon::setTestNow('2026-06-26 12:00:00');
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $agent = User::factory()->create(['role' => 'Agent', 'subscription' => 'active', 'status' => 'Active']);
        $rows = [];
        foreach (range(1, 3) as $index) {
            $rows[] = [
                'name' => 'WhatsApp '.$index,
                'phone' => '+44770091000'.$index,
                'source' => 'whatsapp',
                'source_record_id' => 'wa-live-'.$index,
                'inquiry_status' => 'new',
                'stage' => 'New Lead',
                'first_inquiry_at' => '2026-06-26 09:00:00',
                'lead_received_at' => null,
                'last_message_at' => '2026-06-26 09:00:00',
                'created_at' => '2026-06-26 09:00:00',
                'updated_at' => now(),
            ];
        }
        foreach (range(1, 4) as $index) {
            $rows[] = [
                'name' => 'Meta '.$index,
                'phone' => '+44770092000'.$index,
                'source' => 'meta_ads',
                'source_record_id' => 'meta-live-'.$index,
                'inquiry_status' => $index === 4 ? 'contacted' : 'new',
                'stage' => 'New Lead',
                'assigned_agent_id' => $index === 4 ? $agent->id : null,
                'first_response_at' => $index === 4 ? '2026-06-26 10:00:00' : null,
                'last_agent_message_at' => $index === 4 ? '2026-06-26 10:00:00' : null,
                'lead_received_at' => '2026-06-26 08:00:00',
                'first_inquiry_at' => '2026-06-25 08:00:00',
                'last_message_at' => '2026-06-26 08:00:00',
                'created_at' => '2026-06-26 08:00:00',
                'updated_at' => now(),
            ];
        }
        $rows[] = [
            'name' => 'Legacy Sheet',
            'phone' => '+447700930001',
            'source' => 'google_sheet',
            'source_record_id' => 'legacy-live',
            'inquiry_status' => 'new',
            'stage' => 'New Lead',
            'lead_received_at' => '2026-06-26 07:00:00',
            'first_inquiry_at' => '2026-06-26 07:00:00',
            'created_at' => '2026-06-26 07:00:00',
            'updated_at' => now(),
        ];
        $defaults = [
            'destination' => '',
            'assigned_agent_id' => null,
            'first_response_at' => null,
            'last_agent_message_at' => null,
            'last_customer_message_at' => null,
            'last_message_at' => null,
            'lead_received_at' => null,
            'first_inquiry_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $rows = array_map(fn ($row) => array_merge($defaults, $row), $rows);
        DB::table('crm_leads')->insert($rows);

        $this->actingAs($admin)->getJson('/api/inquiries?period=today&source=all_separated')
            ->assertOk()
            ->assertJsonPath('stats.today_whatsapp', 3)
            ->assertJsonPath('stats.today_meta_ads', 4)
            ->assertJsonPath('stats.new', 7)
            ->assertJsonPath('stats.unassigned', 6)
            ->assertJsonPath('stats.handled', 1)
            ->assertJsonCount(7, 'leads');

        $this->actingAs($admin)->getJson('/api/inquiries?period=today&source=meta_ads')
            ->assertOk()
            ->assertJsonPath('stats.today_whatsapp', 0)
            ->assertJsonPath('stats.today_meta_ads', 4)
            ->assertJsonPath('stats.new', 4)
            ->assertJsonCount(4, 'leads');

        $this->actingAs($admin)->getJson('/api/inquiries?period=today&source=legacy_archive')
            ->assertOk()
            ->assertJsonPath('stats.new', 1)
            ->assertJsonPath('leads.0.name', 'Legacy Sheet');
    }

    public function test_sync_rejects_non_google_urls(): void
    {
        config()->set('services.google_sheet_leads.csv_url', 'https://example.com/leads.csv');
        $this->artisan('inquiries:sync-google-sheet')->assertFailed();
        Http::assertNothingSent();
    }
}
