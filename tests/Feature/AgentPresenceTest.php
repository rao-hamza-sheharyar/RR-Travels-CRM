<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentPresenceTest extends TestCase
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

    public function test_agent_with_null_last_seen_is_offline(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $this->user('Jenny', 'Agent', ['last_seen_at' => null]);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(1, $payload['totals']['total_agent_accounts']);
        $this->assertSame(0, $payload['totals']['online_agents']);
        $this->assertSame(0, $payload['totals']['away_agents']);
        $this->assertSame(1, $payload['totals']['offline_agents']);
        $this->assertSame('offline', $payload['agents'][0]['presence_status']);
        $this->assertSame('Never seen', $payload['agents'][0]['last_seen_human']);
    }

    public function test_recent_heartbeat_makes_agent_online(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent', ['last_seen_at' => now()->subMinute()]);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(1, $payload['totals']['online_agents']);
        $this->assertSame('online', collect($payload['agents'])->firstWhere('agent_id', $agent->id)['presence_status']);
    }

    public function test_heartbeat_older_than_two_minutes_makes_agent_away(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent', ['last_seen_at' => now()->subMinutes(5)]);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(1, $payload['totals']['away_agents']);
        $this->assertSame('away', collect($payload['agents'])->firstWhere('agent_id', $agent->id)['presence_status']);
    }

    public function test_heartbeat_older_than_ten_minutes_makes_agent_offline(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $agent = $this->user('Jenny', 'Agent', ['last_seen_at' => now()->subMinutes(11)]);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(1, $payload['totals']['offline_agents']);
        $this->assertSame('offline', collect($payload['agents'])->firstWhere('agent_id', $agent->id)['presence_status']);
    }

    public function test_super_admin_is_not_included_in_agent_presence_totals(): void
    {
        $super = $this->user('Owner', 'Super Admin', ['last_seen_at' => now()]);
        $this->user('Jenny', 'Agent', ['last_seen_at' => now()]);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(1, $payload['totals']['total_agent_accounts']);
        $this->assertSame(1, $payload['totals']['online_agents']);
    }

    public function test_heartbeat_updates_only_authenticated_user(): void
    {
        $agent = $this->user('Jenny', 'Agent', ['last_seen_at' => null]);
        $other = $this->user('Peter', 'Agent', ['last_seen_at' => null]);

        $this->actingAs($agent)
            ->postJson('/api/presence/heartbeat', ['user_id' => $other->id])
            ->assertOk()
            ->assertJsonStructure(['server_time']);

        $this->assertNotNull($agent->fresh()->last_seen_at);
        $this->assertNull($other->fresh()->last_seen_at);
    }

    public function test_heartbeat_requires_authentication(): void
    {
        $this->postJson('/api/presence/heartbeat')->assertUnauthorized();
    }

    public function test_online_count_is_independent_of_assigned_lead_count(): void
    {
        $super = $this->user('Owner', 'Super Admin');
        $this->user('Jenny', 'Agent', ['last_seen_at' => now()]);
        $this->user('Peter', 'Agent', ['last_seen_at' => null]);

        $payload = $this->actingAs($super)->getJson('/api/agent-activity/summary')->assertOk()->json();

        $this->assertSame(2, $payload['totals']['total_agent_accounts']);
        $this->assertSame(1, $payload['totals']['online_agents']);
        $this->assertSame(0, $payload['totals']['assigned']);
    }

    private function user(string $name, string $role, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '.', $name)).'@example.test',
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ], $overrides));
    }
}