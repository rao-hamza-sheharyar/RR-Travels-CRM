<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SimplifiedAgentActivityTest extends TestCase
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

    public function test_summary_hides_inactive_agents_and_returns_four_item_owner_brief(): void
    {
        $owner = $this->user('Owner', 'Super Admin');
        $active = $this->user('Active Agent', 'Agent');
        $inactive = $this->user('Inactive Agent', 'Agent', false, 'Inactive');

        $waitingLead = $this->lead($active, [
            'name' => 'Waiting Customer',
            'follow_up_due_at' => now()->subMinutes(10),
        ]);
        $this->activity($waitingLead, $active, 'outbound', now()->subHour(), 'Agent reply');
        $this->activity($waitingLead, $active, 'inbound', now()->subMinutes(5), 'Customer waiting');

        $this->lead($inactive, [
            'name' => 'Hidden Inactive Customer',
            'phone' => '+447700900099',
            'normalized_phone' => '447700900099',
        ]);

        $response = $this->actingAs($owner)
            ->getJson('/api/agent-activity/summary')
            ->assertOk()
            ->assertJsonCount(1, 'agents')
            ->assertJsonPath('agents.0.name', 'Active Agent')
            ->assertJsonPath('totals.total_agent_accounts', 1)
            ->assertJsonPath('owner_brief.customer_waiting', 1)
            ->assertJsonPath('owner_brief.overdue', 1)
            ->assertJsonPath('ui.default_mode', 'simple')
            ->assertJsonPath('ui.refresh_interval_seconds', 30);

        $this->assertSame(
            ['online_agents', 'customer_waiting', 'untouched_over_60_minutes', 'overdue'],
            $response->json('ui.primary_cards')
        );
    }

    public function test_inactive_agent_detail_is_not_exposed(): void
    {
        $owner = $this->user('Owner', 'Super Admin');
        $inactive = $this->user('Inactive Agent', 'Agent', false, 'Inactive');

        $this->actingAs($owner)
            ->getJson('/api/agent-activity/agents/'.$inactive->id)
            ->assertNotFound();
    }

    private function user(string $name, string $role, bool $active = true, string $status = 'Active'): User
    {
        $attributes = [
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'role' => $role,
            'subscription' => 'active',
            'status' => $status,
        ];

        if (Schema::hasColumn('users', 'is_active')) {
            $attributes['is_active'] = $active;
        }

        return User::factory()->create($attributes);
    }

    private function lead(User $agent, array $overrides = []): int
    {
        return DB::table('crm_leads')->insertGetId(array_merge([
            'name' => 'Activity Traveller',
            'phone' => '+447700900010',
            'normalized_phone' => '447700900010',
            'email' => 'activity.traveller@example.test',
            'destination' => 'Dubai',
            'stage' => 'New Lead',
            'source' => 'whatsapp',
            'inquiry_status' => 'new',
            'assigned_agent_id' => $agent->id,
            'assigned_at' => now()->subHours(2),
            'first_inquiry_at' => now()->subHours(2),
            'last_message_at' => now()->subMinutes(5),
            'created_at' => now()->subHours(2),
            'updated_at' => now(),
        ], $overrides));
    }

    private function activity(int $leadId, User $agent, string $direction, Carbon $occurredAt, string $body): void
    {
        DB::table('lead_communication_activities')->insert([
            'lead_id' => $leadId,
            'agent_id' => $agent->id,
            'channel' => 'whatsapp',
            'direction' => $direction,
            'provider' => 'twilio',
            'provider_sid' => 'TEST-'.str()->uuid(),
            'external_event_id' => 'TEST-EVENT-'.str()->uuid(),
            'status' => $direction === 'inbound' ? 'received' : 'sent',
            'body_preview' => $body,
            'metadata' => json_encode(['test' => true]),
            'occurred_at' => $occurredAt,
            'created_at' => $occurredAt,
            'updated_at' => $occurredAt,
        ]);
    }
}
