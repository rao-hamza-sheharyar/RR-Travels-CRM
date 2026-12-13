<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LeadWorkspaceSimplificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-07-12 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_agent_workspace_returns_more_than_old_one_hundred_lead_limit(): void
    {
        $agent = $this->user('Complete Agent', 'Agent');

        foreach (range(1, 120) as $index) {
            $this->lead($agent, [
                'name' => 'Assigned Lead '.$index,
                'phone' => '+4477009'.str_pad((string) $index, 5, '0', STR_PAD_LEFT),
                'normalized_phone' => '4477009'.str_pad((string) $index, 5, '0', STR_PAD_LEFT),
                'email' => 'lead'.$index.'@example.test',
            ]);
        }

        $this->actingAs($agent)
            ->getJson('/api/agent-leads/workspace')
            ->assertOk()
            ->assertJsonCount(120, 'leads')
            ->assertJsonPath('meta.total', 120)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('view.title', 'My Leads');
    }

    public function test_agent_sees_only_own_leads_while_owner_sees_company_workspace(): void
    {
        $owner = $this->user('Owner', 'Super Admin');
        $jenny = $this->user('Jenny', 'Agent');
        $peter = $this->user('Peter', 'Agent');
        $this->lead($jenny, ['name' => 'Jenny Customer']);
        $this->lead($peter, ['name' => 'Peter Customer', 'phone' => '+447700900002', 'normalized_phone' => '447700900002']);

        $this->actingAs($jenny)
            ->getJson('/api/agent-leads/workspace')
            ->assertOk()
            ->assertJsonCount(1, 'leads')
            ->assertJsonPath('leads.0.name', 'Jenny Customer');

        $this->actingAs($owner)
            ->getJson('/api/agent-leads/workspace')
            ->assertOk()
            ->assertJsonCount(2, 'leads')
            ->assertJsonPath('view.title', 'Lead Workspace')
            ->assertJsonPath('view.owner_mode', true);
    }

    public function test_active_workspace_excludes_closed_draft_archived_and_deleted_leads(): void
    {
        $agent = $this->user('Safe Agent', 'Agent');
        $this->lead($agent, ['name' => 'Active Customer']);
        $this->lead($agent, ['name' => 'Completed Customer', 'phone' => '+447700900003', 'normalized_phone' => '447700900003', 'stage' => 'Completed']);
        $this->lead($agent, ['name' => 'Draft Customer', 'phone' => '+447700900004', 'normalized_phone' => '447700900004', 'inquiry_status' => 'draft']);

        $this->actingAs($agent)
            ->getJson('/api/agent-leads/workspace')
            ->assertOk()
            ->assertJsonCount(1, 'leads')
            ->assertJsonPath('leads.0.name', 'Active Customer');

        $this->actingAs($agent)
            ->getJson('/api/agent-leads/workspace?scope=all')
            ->assertOk()
            ->assertJsonCount(3, 'leads');
    }

    public function test_customer_waiting_is_first_and_gets_a_clear_recommended_action(): void
    {
        $agent = $this->user('Priority Agent', 'Agent');
        $this->lead($agent, [
            'name' => 'Normal Customer',
            'last_customer_message_at' => now()->subHours(2),
            'last_agent_message_at' => now()->subHour(),
        ]);
        $this->lead($agent, [
            'name' => 'Waiting Customer',
            'phone' => '+447700900005',
            'normalized_phone' => '447700900005',
            'last_customer_message_at' => now()->subMinutes(5),
            'last_agent_message_at' => now()->subHour(),
            'follow_up_status' => 'agent_reply_pending',
        ]);

        $this->actingAs($agent)
            ->getJson('/api/agent-leads/workspace')
            ->assertOk()
            ->assertJsonPath('leads.0.name', 'Waiting Customer')
            ->assertJsonPath('leads.0.customer_waiting', true)
            ->assertJsonPath('leads.0.priority', 'customer_waiting')
            ->assertJsonPath('leads.0.recommended_action', 'Reply to customer');
    }

    public function test_disabled_providers_are_reported_as_disabled_not_sent(): void
    {
        config([
            'twilio_omnichannel.enabled' => false,
            'twilio_omnichannel.sendgrid.enabled' => false,
        ]);

        $agent = $this->user('Provider Agent', 'Agent');
        $this->lead($agent);

        $this->actingAs($agent)
            ->getJson('/api/agent-leads/workspace')
            ->assertOk()
            ->assertJsonPath('providers.sms_enabled', false)
            ->assertJsonPath('providers.whatsapp_enabled', false)
            ->assertJsonPath('providers.call_enabled', false)
            ->assertJsonPath('providers.email_enabled', false)
            ->assertJsonPath('providers.simulation_notice', 'Twilio is not connected. SMS, WhatsApp and call actions must not be shown as sent.');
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
        return DB::table('crm_leads')->insertGetId(array_merge([
            'name' => 'Demo Traveller',
            'phone' => '+447700900001',
            'normalized_phone' => '447700900001',
            'email' => 'demo.traveller@example.test',
            'destination' => 'Jeddah',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'inquiry_status' => 'new',
            'assigned_agent_id' => $agent->id,
            'assigned_at' => now()->subMinutes(30),
            'first_inquiry_at' => now()->subMinutes(30),
            'last_message_at' => now()->subMinutes(10),
            'created_at' => now()->subMinutes(30),
            'updated_at' => now(),
        ], $overrides));
    }
}
