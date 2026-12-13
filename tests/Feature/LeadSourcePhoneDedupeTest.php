<?php

namespace Tests\Feature;

use App\Models\WhatsappConversation;
use App\Services\LeadControlStatsService;
use App\Services\LeadInquiryService;
use App\Services\LeadPhoneDedupeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LeadSourcePhoneDedupeTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_after_meta_ads_uses_one_lead_with_both_badges(): void
    {
        $service = app(LeadInquiryService::class);
        $meta = $service->import($this->metaRow('META-1', 'Larry', 'p:+447904549641'), 'meta_ads');

        $conversation = WhatsappConversation::create([
            'customer_name' => 'ZinzABS',
            'phone' => '+447904549641',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        $leadId = $service->syncWhatsappInbound($conversation, 'Hello from WhatsApp', ['timestamp' => now()->timestamp]);

        $this->assertSame((int) $meta['id'], $leadId);
        $this->assertSame(1, DB::table('crm_leads')->where('normalized_phone', '447904549641')->count());
        $this->assertEquals($leadId, $conversation->fresh()->lead_id);
        $this->assertLeadHasSources($leadId, ['meta_ads', 'whatsapp']);
    }

    public function test_meta_ads_after_whatsapp_uses_one_lead_with_both_badges(): void
    {
        $service = app(LeadInquiryService::class);
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Larry',
            'phone' => '+44 7904 549641',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        $leadId = $service->syncWhatsappInbound($conversation, 'WhatsApp first', ['timestamp' => now()->timestamp]);

        $meta = $service->import($this->metaRow('META-2', 'Larry Meta', 'p:+447904549641'), 'meta_ads');

        $this->assertSame($leadId, (int) $meta['id']);
        $this->assertSame(1, DB::table('crm_leads')->where('normalized_phone', '447904549641')->count());
        $this->assertLeadHasSources($leadId, ['whatsapp', 'meta_ads']);
    }

    public function test_unique_counts_do_not_double_count_same_phone_with_two_sources(): void
    {
        $service = app(LeadInquiryService::class);
        $lead = $service->import($this->metaRow('META-3', 'Larry', 'p:+447904549641'), 'meta_ads');
        $conversation = WhatsappConversation::create([
            'customer_name' => 'Larry',
            'phone' => '+447904549641',
            'status' => 'Open',
            'priority' => 'Normal',
        ]);
        $service->syncWhatsappInbound($conversation, 'WhatsApp same lead', ['timestamp' => now()->timestamp]);

        $stats = app(LeadControlStatsService::class);
        $base = $stats->baseQuery(['source' => 'all_combined', 'period' => 'today']);
        $top = $stats->topStats($base);

        $this->assertSame(1, $top['new']);
        $this->assertSame(1, $top['today_whatsapp']);
        $this->assertSame(1, $top['today_meta_ads']);
        $this->assertLeadHasSources((int) $lead['id'], ['meta_ads', 'whatsapp']);
    }

    public function test_existing_duplicate_rows_can_be_merged_by_phone(): void
    {
        $canonicalId = DB::table('crm_leads')->insertGetId([
            'name' => 'Larry',
            'phone' => 'p:+447904549641',
            'normalized_phone' => '447904549641',
            'source' => 'meta_ads',
            'source_badges' => json_encode(['meta_ads']),
            'stage' => 'New Lead',
            'inquiry_status' => 'new',
            'first_inquiry_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $duplicateId = DB::table('crm_leads')->insertGetId([
            'name' => 'ZinzABS',
            'phone' => '+44 7904 549641',
            'normalized_phone' => '447904549641',
            'source' => 'whatsapp',
            'source_badges' => json_encode(['whatsapp']),
            'stage' => 'New Lead',
            'inquiry_status' => 'new',
            'first_inquiry_at' => now()->addMinute(),
            'created_at' => now()->addMinute(),
            'updated_at' => now()->addMinute(),
        ]);
        $conversationId = DB::table('whatsapp_conversations')->insertGetId([
            'lead_id' => $duplicateId,
            'customer_name' => 'ZinzABS',
            'phone' => '+447904549641',
            'status' => 'Open',
            'priority' => 'Normal',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $summary = app(LeadPhoneDedupeService::class)->reconcile('+447904549641', true);

        $this->assertSame(1, $summary['merged']);
        $this->assertEquals($canonicalId, DB::table('whatsapp_conversations')->where('id', $conversationId)->value('lead_id'));
        $this->assertEquals($canonicalId, DB::table('crm_leads')->where('id', $duplicateId)->value('merged_into_lead_id'));
        $this->assertEquals('duplicate', DB::table('crm_leads')->where('id', $duplicateId)->value('inquiry_status'));
        $this->assertLeadHasSources($canonicalId, ['meta_ads', 'whatsapp']);
    }

    private function metaRow(string $id, string $name, string $phone): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'phone' => $phone,
            'email' => strtolower($name).'@example.test',
            'created_time' => now()->toDateTimeString(),
            'message' => 'Meta Ads inquiry',
            'campaign_name' => 'Summer Flight Deals',
        ];
    }

    private function assertLeadHasSources(int $leadId, array $expected): void
    {
        $lead = DB::table('crm_leads')->where('id', $leadId)->first();
        $sources = array_values(array_filter(array_merge(
            [$lead->source ?? null],
            json_decode((string) ($lead->source_badges ?? '[]'), true) ?: []
        )));

        foreach ($expected as $source) {
            $this->assertContains($source, $sources);
        }
    }
}
