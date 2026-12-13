<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DraftLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_can_move_lead_to_draft_without_deleting_it(): void
    {
        $agent = $this->user('Agent');
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Draft Customer', 'destination' => 'Dubai', 'stage' => 'New Lead',
            'value' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($agent)->postJson("/api/drafts/leads/{$leadId}", ['reason' => 'Needs review'])->assertCreated();

        $this->assertDatabaseHas('crm_leads', ['id' => $leadId]);
        $this->actingAs($agent)->getJson('/api/crm/leads')->assertOk()->assertJsonMissing(['id' => $leadId]);
        $this->actingAs($agent)->getJson('/api/drafts')->assertOk()->assertJsonFragment(['resource_id' => $leadId, 'draft_reason' => 'Needs review']);
    }

    public function test_only_super_admin_can_restore_or_permanently_delete(): void
    {
        $agent = $this->user('Agent');
        $admin = $this->user('Admin');
        $superAdmin = $this->user('Super Admin');
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Protected Draft', 'destination' => 'Jeddah', 'stage' => 'New Lead',
            'value' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $draftId = $this->actingAs($agent)->postJson("/api/drafts/leads/{$leadId}")->json('id');

        $this->actingAs($admin)->deleteJson("/api/crm/leads/{$leadId}")->assertForbidden();
        $this->actingAs($admin)->postJson("/api/drafts/{$draftId}/restore")->assertForbidden();
        $this->actingAs($superAdmin)->postJson("/api/drafts/{$draftId}/restore")->assertOk();

        $this->assertDatabaseHas('crm_drafts', ['id' => $draftId, 'lifecycle_status' => 'active']);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $superAdmin->id, 'action' => 'draft.restored']);
    }

    public function test_super_admin_archives_booking_with_linked_records_and_restore_clears_archive(): void
    {
        $superAdmin = $this->user('Super Admin');
        $bookingId = DB::table('bookings')->insertGetId([
            'booking_no' => 'BKG-ARCH-1',
            'customer_name' => 'Shafqat Hussain',
            'package_title' => 'Flight',
            'destination' => 'Dubai',
            'departure_date' => now()->addWeek()->toDateString(),
            'status' => 'Confirmed',
            'total_amount' => 500,
            'paid_amount' => 250,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'invoice_no' => 'INV-ARCH-1',
            'customer_name' => 'Shafqat Hussain',
            'booking_no' => 'BKG-ARCH-1',
            'booking_id' => $bookingId,
            'amount' => 250,
            'method' => 'Bank',
            'status' => 'Paid',
            'payment_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($superAdmin)
            ->deleteJson("/api/crm/bookings/{$bookingId}")
            ->assertOk()
            ->assertJsonPath('archived', true);

        $this->assertNotNull(DB::table('bookings')->where('id', $bookingId)->value('deleted_at'));
        $this->assertDatabaseHas('crm_drafts', ['resource_type' => 'bookings', 'resource_id' => $bookingId, 'lifecycle_status' => 'draft']);
        $this->assertDatabaseHas('crm_drafts', ['resource_type' => 'payments', 'resource_id' => $paymentId, 'lifecycle_status' => 'draft']);

        $this->actingAs($superAdmin)->getJson('/api/overview')->assertOk()
            ->assertJsonMissing(['customer_name' => 'Shafqat Hussain']);
        $draftId = DB::table('crm_drafts')->where('resource_type', 'bookings')->where('resource_id', $bookingId)->value('id');
        $this->actingAs($superAdmin)->getJson('/api/drafts')->assertOk()
            ->assertJsonFragment(['status_label' => 'Archived Booking'])
            ->assertJsonFragment(['status_label' => 'Archived Payment']);

        $this->actingAs($superAdmin)->postJson("/api/drafts/{$draftId}/restore")->assertOk();

        $this->assertNull(DB::table('bookings')->where('id', $bookingId)->value('deleted_at'));
        $this->assertDatabaseHas('crm_drafts', ['resource_type' => 'bookings', 'resource_id' => $bookingId, 'lifecycle_status' => 'active']);
        $this->assertDatabaseHas('crm_drafts', ['resource_type' => 'payments', 'resource_id' => $paymentId, 'lifecycle_status' => 'active']);
    }

    public function test_agent_cannot_archive_booking(): void
    {
        $agent = $this->user('Agent');
        $bookingId = DB::table('bookings')->insertGetId([
            'booking_no' => 'BKG-AGENT-1',
            'customer_name' => 'Agent Protected',
            'package_title' => 'Flight',
            'destination' => 'Dubai',
            'departure_date' => now()->addWeek()->toDateString(),
            'status' => 'Confirmed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($agent)->deleteJson("/api/crm/bookings/{$bookingId}")->assertForbidden();
    }

    public function test_booking_trip_type_controls_return_date(): void
    {
        $admin = $this->user('Admin');

        $oneWay = $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->bookingPayload([
                'booking_no' => 'BKG-ONEWAY-1',
                'flight_type' => 'One Way',
                'return_date' => now()->addDays(10)->toDateString(),
            ]))
            ->assertCreated()
            ->json();

        $this->assertNull(DB::table('bookings')->where('id', $oneWay['id'])->value('return_date'));

        $return = $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->bookingPayload([
                'booking_no' => 'BKG-RETURN-1',
                'flight_type' => 'Return',
                'return_date' => now()->addDays(10)->toDateString(),
            ]))
            ->assertCreated()
            ->json();

        $this->assertNotNull(DB::table('bookings')->where('id', $return['id'])->value('return_date'));

        $this->actingAs($admin)
            ->patchJson("/api/crm/bookings/{$return['id']}", ['flight_type' => 'One Way', 'return_date' => now()->addDays(20)->toDateString()])
            ->assertOk();

        $this->assertNull(DB::table('bookings')->where('id', $return['id'])->value('return_date'));
    }

    private function bookingPayload(array $overrides = []): array
    {
        return array_replace([
            'booking_no' => 'BKG-TEST-1',
            'booking_date' => now()->toDateString(),
            'customer_name' => 'Trip Customer',
            'customer_email' => 'trip@example.com',
            'customer_phone' => '+447700900123',
            'source' => 'Newsletter',
            'agent_name' => 'Admin',
            'booking_brand' => 'RR Travels',
            'services' => 'Flight',
            'paying_by' => 'Self',
            'due_date' => now()->addDays(3)->toDateString(),
            'flight_supplier' => 'Airline',
            'departure_airport' => 'LHR',
            'destination_airport' => 'DXB',
            'via' => 'Direct',
            'flight_type' => 'Return',
            'departure_date' => now()->addDays(5)->toDateString(),
            'return_date' => now()->addDays(12)->toDateString(),
            'cabin_class' => 'Economy',
            'airline' => 'British Airways',
            'pnr' => 'ABC123',
            'gds' => 'World Span',
            'pnr_expiry' => now()->addDays(2)->toDateString(),
            'fare_expiry' => now()->addDays(2)->toDateString(),
            'basic_cost' => 100,
            'tax_cost' => 10,
            'apc_cost' => 5,
            'safi_cost' => 5,
            'bank_fee' => 0,
            'card_fee' => 0,
            'apc_payable' => 0,
            'misc_fee' => 0,
            'passengers' => [[
                'first_name' => 'Trip',
                'surname' => 'Customer',
                'passenger_type' => 'Adult',
                'flight_amount' => 120,
                'total_amount' => 120,
            ]],
        ], $overrides);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'subscription' => 'active', 'status' => 'Active']);
    }
}
