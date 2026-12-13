<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SuperAdminAgentActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-07-10 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_super_admin_can_access_all_agent_activity_endpoints(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $lead = $this->lead($agent);
        $this->activity($lead, $agent, 'whatsapp', 'outbound', now(), 'Hello');

        $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk();
        $this->actingAs($super)->getJson('/api/agent-activity/agents/'.$agent->id)->assertOk();
        $this->actingAs($super)->getJson('/api/agent-activity/leads/'.$lead.'/timeline')->assertOk();
    }

    public function test_non_super_admin_roles_are_forbidden_and_guest_is_unauthenticated(): void
    {
        $roles = ['Admin', 'Manager', 'Agent', 'Finance Team', 'Finance', 'Visa Officer'];
        foreach ($roles as $role) {
            $this->actingAs($this->user($role.' User', $role))
                ->getJson('/api/agent-activity/summary')
                ->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/agent-activity/summary')->assertUnauthorized();
    }

    public function test_summary_totals_are_correct_for_two_agents(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $jenny = $this->user('Jenny', 'Agent');
        $peter = $this->user('Peter', 'Agent');
        $jennyLead = $this->lead($jenny, ['first_inquiry_at' => now()->subHours(2), 'assigned_at' => now()->subHours(2)]);
        $peterLead = $this->lead($peter, [
            'name' => 'Peter Customer',
            'assigned_at' => now()->subMinutes(30),
            'first_inquiry_at' => now()->subMinutes(30),
        ]);

        $this->activity($jennyLead, $jenny, 'whatsapp', 'outbound', now()->subMinutes(80), 'First reply');
        $this->activity($jennyLead, $jenny, 'sms', 'outbound', now()->subMinutes(70), 'SMS reply');
        $this->activity($peterLead, $peter, 'email', 'outbound', now()->subMinutes(10), 'Email reply');

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(2, $payload['totals']['agents']);
        $this->assertSame(2, $payload['totals']['assigned']);
        $this->assertSame(2, $payload['totals']['contacted']);
        $this->assertSame(0, $payload['totals']['untouched']);
        $this->assertSame(1, $payload['totals']['whatsapp']);
        $this->assertSame(1, $payload['totals']['sms']);
        $this->assertSame(1, $payload['totals']['emails']);
    }

    public function test_untouched_lead_detection_works(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $this->lead($agent);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(1, $payload['totals']['untouched']);
        $this->assertSame(0, $payload['totals']['contacted']);
    }

    public function test_overdue_follow_up_detection_works(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $lead = $this->lead($agent, ['follow_up_due_at' => now()->subHour()]);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/agents/'.$agent->id)->assertOk()->json();

        $this->assertSame(1, $payload['summary']['overdue']);
        $this->assertContains('follow_up_overdue', $payload['leads'][0]['risk_flags']);
        $this->assertSame($lead, $payload['leads'][0]['id']);
    }

    public function test_customer_waiting_flag_works_when_latest_activity_is_inbound(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $lead = $this->lead($agent, [
            'assigned_at' => now()->subMinutes(30),
            'first_inquiry_at' => now()->subMinutes(30),
        ]);
        $this->activity($lead, $agent, 'whatsapp', 'outbound', now()->subMinutes(20), 'Agent reply');
        $this->activity($lead, $agent, 'whatsapp', 'inbound', now()->subMinutes(5), 'Customer waiting');

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/agents/'.$agent->id)->assertOk()->json();

        $this->assertContains('customer_waiting', $payload['leads'][0]['risk_flags']);
    }

    public function test_summary_counts_customer_waiting_and_untouched_sla_risks(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $waitingLead = $this->lead($agent, ['assigned_at' => now()->subHours(3), 'first_inquiry_at' => now()->subHours(3)]);
        $this->lead($agent, ['name' => 'Untouched SLA', 'assigned_at' => now()->subHours(2), 'first_inquiry_at' => now()->subHours(2)]);
        $this->activity($waitingLead, $agent, 'whatsapp', 'outbound', now()->subMinutes(45), 'Agent reply');
        $this->activity($waitingLead, $agent, 'whatsapp', 'inbound', now()->subMinutes(10), 'Customer waiting');

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(1, $payload['totals']['customer_waiting']);
        $this->assertSame(1, $payload['totals']['untouched_over_60_minutes']);
        $this->assertSame(2, $payload['totals']['assigned']);
        $this->assertSame('Customers Waiting', $payload['alerts'][0]['label']);
        $this->assertSame(1, $payload['alerts'][0]['count']);
    }

    public function test_average_first_response_time_is_averaged_across_multiple_contacted_leads(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $first = $this->lead($agent, ['assigned_at' => now()->subMinutes(30), 'first_inquiry_at' => now()->subMinutes(30)]);
        $second = $this->lead($agent, ['name' => 'Second Lead', 'assigned_at' => now()->subMinutes(60), 'first_inquiry_at' => now()->subMinutes(60)]);
        $this->activity($first, $agent, 'sms', 'outbound', now()->subMinutes(20), '10 minute reply');
        $this->activity($second, $agent, 'sms', 'outbound', now()->subMinutes(20), '40 minute reply');

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertEquals(25.0, $payload['agents'][0]['average_first_response_minutes']);
        $this->assertEquals(25.0, $payload['totals']['average_first_response_minutes']);
    }

    public function test_negative_first_response_timings_are_excluded_from_average(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $lead = $this->lead($agent, ['assigned_at' => now(), 'first_inquiry_at' => now()]);
        $this->activity($lead, $agent, 'sms', 'outbound', now()->subMinutes(10), 'Legacy reply before assignment');

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertNull($payload['agents'][0]['average_first_response_minutes']);
        $this->assertSame('No tracked data', $payload['agents'][0]['average_first_response_human']);
        $this->assertNull($payload['totals']['average_first_response_minutes']);
    }

    public function test_no_valid_outbound_returns_no_tracked_data_without_historical_risk(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $this->lead($agent, ['assigned_at' => now()->subHours(2), 'first_inquiry_at' => now()->subHours(2)]);

        $payload = $this->actingAs($super)
            ->getJson('/api/agent-activity/agents/'.$agent->id.'?priority=all')
            ->assertOk()
            ->json();

        $this->assertSame(0, $payload['summary']['untracked_history']);
        $this->assertSame('tracked_period', $payload['leads'][0]['tracking_status']);
        $this->assertSame('limited', $payload['leads'][0]['tracking_confidence']);
        $this->assertContains('no_tracked_outbound', $payload['leads'][0]['risk_flags']);
        $this->assertSame('No tracked data', $payload['leads'][0]['first_response_human']);
    }

    public function test_priority_tabs_filter_agent_detail_rows(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $waitingLead = $this->lead($agent, [
            'name' => 'Waiting Customer',
            'assigned_at' => now()->subMinutes(30),
            'first_inquiry_at' => now()->subMinutes(30),
        ]);
        $this->lead($agent, ['name' => 'Quiet Customer']);
        $this->activity($waitingLead, $agent, 'whatsapp', 'outbound', now()->subMinutes(20), 'Agent reply');
        $this->activity($waitingLead, $agent, 'whatsapp', 'inbound', now()->subMinutes(5), 'Customer waiting');

        $payload = $this->actingAs($super)
            ->getJson('/api/agent-activity/agents/'.$agent->id.'?priority=customer_waiting')
            ->assertOk()
            ->json();

        $this->assertSame('customer_waiting', $payload['meta']['priority']);
        $this->assertSame(1, $payload['meta']['total']);
        $this->assertSame('Waiting Customer', $payload['leads'][0]['name']);
    }

    public function test_historical_leads_are_excluded_from_performance_risk(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $this->lead($agent, [
            'name' => 'Historical Lead',
            'assigned_at' => '2026-07-07 12:00:00',
            'first_inquiry_at' => '2026-07-07 12:00:00',
            'follow_up_due_at' => '2026-07-07 13:00:00',
        ]);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(0, $payload['totals']['assigned']);
        $this->assertSame(0, $payload['totals']['untouched']);
        $this->assertSame(0, $payload['totals']['untouched_over_60_minutes']);
        $this->assertSame(0, $payload['totals']['overdue']);
        $this->assertSame(0, $payload['totals']['high_risk']);
        $this->assertSame(1, $payload['coverage']['historical_assigned']);
        $this->assertSame(1, $payload['coverage']['historical_untracked']);
        $this->assertSame('2026-07-08 00:00:00', $payload['coverage']['tracking_started_at']);
    }

    public function test_non_agent_assignments_are_excluded_from_performance_data(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $admin = $this->user('Operations Admin', 'Admin');
        $lead = $this->lead($admin, ['assigned_at' => now()->subHours(2), 'first_inquiry_at' => now()->subHours(2)]);
        $this->activity($lead, $admin, 'whatsapp', 'outbound', now()->subHour(), 'Admin replied');

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(0, $payload['totals']['assigned']);
        $this->assertSame(0, $payload['totals']['contacted']);
        $this->assertSame(1, $payload['coverage']['non_agent_assignments']);
    }

    public function test_historical_outbound_does_not_affect_average_response(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $historical = $this->lead($agent, ['assigned_at' => '2026-07-07 09:00:00', 'first_inquiry_at' => '2026-07-07 09:00:00']);
        $current = $this->lead($agent, ['name' => 'Current Lead', 'assigned_at' => now()->subMinutes(20), 'first_inquiry_at' => now()->subMinutes(20)]);
        $this->activity($historical, $agent, 'whatsapp', 'outbound', '2026-07-20 12:00:00', 'Late historical reply');
        $this->activity($current, $agent, 'whatsapp', 'outbound', now()->subMinutes(10), 'Current reply');

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(1, $payload['totals']['assigned']);
        $this->assertEquals(10.0, $payload['totals']['average_first_response_minutes']);
        $this->assertSame(1, $payload['coverage']['historical_untracked']);
    }

    public function test_alert_values_match_kpi_totals_and_never_exceed_performance_assigned(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $lead = $this->lead($agent, ['assigned_at' => now()->subHours(2), 'first_inquiry_at' => now()->subHours(2)]);
        $this->activity($lead, $agent, 'whatsapp', 'inbound', now()->subMinutes(15), 'Customer waiting');
        $this->lead($agent, ['name' => 'Historical Lead', 'assigned_at' => '2026-07-07 12:00:00', 'first_inquiry_at' => '2026-07-07 12:00:00']);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();
        $alerts = collect($payload['alerts'])->keyBy('key');

        $this->assertSame($payload['totals']['customer_waiting'], $alerts['customer_waiting']['count']);
        $this->assertSame($payload['totals']['untouched_over_60_minutes'], $alerts['untouched']['count']);
        $this->assertSame($payload['totals']['overdue'], $alerts['overdue']['count']);
        foreach ($payload['alerts'] as $alert) {
            $this->assertLessThanOrEqual($payload['totals']['assigned'], $alert['count']);
        }
    }

    public function test_agent_detail_is_paginated(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        for ($i = 0; $i < 30; $i++) {
            $this->lead($agent, ['name' => 'Lead '.$i]);
        }

        $payload = $this->actingAs($super)
            ->getJson('/api/agent-activity/agents/'.$agent->id.'?per_page=10&page=2&priority=all')
            ->assertOk()
            ->json();

        $this->assertSame(30, $payload['meta']['total']);
        $this->assertSame(10, $payload['meta']['per_page']);
        $this->assertCount(10, $payload['leads']);
    }

    public function test_lead_timeline_is_chronological(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $lead = $this->lead($agent);
        $this->activity($lead, $agent, 'sms', 'outbound', now()->subMinutes(5), 'Second');
        $this->activity($lead, $agent, 'sms', 'outbound', now()->subMinutes(15), 'First');

        $timeline = $this->actingAs($super)
            ->getJson('/api/agent-activity/leads/'.$lead.'/timeline')
            ->assertOk()
            ->json('timeline');

        $this->assertSame('First', $timeline[0]['body_preview']);
        $this->assertSame('Second', $timeline[1]['body_preview']);
    }

    public function test_timeline_returns_action_labels_and_duration_without_raw_metadata(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent');
        $lead = $this->lead($agent);
        $this->activity($lead, $agent, 'call', 'outbound', now()->subMinutes(5), 'Called customer');

        $timeline = $this->actingAs($super)
            ->getJson('/api/agent-activity/leads/'.$lead.'/timeline')
            ->assertOk()
            ->json('timeline');

        $this->assertSame('Call sent simulated', $timeline[0]['action_label']);
        $this->assertSame('3 min', $timeline[0]['duration_human']);
        $this->assertArrayNotHasKey('metadata', $timeline[0]);
    }

    private function user(string $name, string $role): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function lead(User $agent, array $overrides = []): int
    {
        $now = now();
        $name = $overrides['name'] ?? 'Demo Traveller '.str()->random(5);

        return DB::table('crm_leads')->insertGetId(array_merge([
            'name' => $name,
            'phone' => '+447700900000',
            'normalized_phone' => '447700900000',
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'destination' => 'Banjul',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'inquiry_status' => 'new',
            'assigned_agent_id' => $agent->id,
            'assigned_at' => $now,
            'first_inquiry_at' => $now,
            'last_message_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function activity(int $leadId, User $agent, string $channel, string $direction, $occurredAt, string $body): void
    {
        DB::table('lead_communication_activities')->insert([
            'lead_id' => $leadId,
            'agent_id' => $agent->id,
            'channel' => $channel,
            'direction' => $direction,
            'provider' => $channel === 'email' ? 'sendgrid' : 'twilio',
            'provider_sid' => 'SIM-'.str()->uuid(),
            'external_event_id' => 'EVT-'.str()->uuid(),
            'status' => 'simulated',
            'body_preview' => $body,
            'metadata' => json_encode(array_filter([
                'test' => true,
                'duration_seconds' => $channel === 'call' ? 180 : null,
            ], fn ($value) => $value !== null)),
            'occurred_at' => $occurredAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($channel === 'call') {
            DB::table('twilio_call_events')->insert([
                'activity_id' => null,
                'lead_id' => $leadId,
                'call_sid' => 'CA'.str()->random(8),
                'event_id' => 'completed',
                'direction' => $direction,
                'status' => 'completed',
                'duration_seconds' => 180,
                'payload' => json_encode(['test' => true]),
                'occurred_at' => $occurredAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
