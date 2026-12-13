<?php

namespace Tests\Feature;

use App\Models\EsignDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AgentBookingEsignVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_agents_only_see_and_update_their_own_bookings(): void
    {
        $jenny = $this->user('Jenny', 'Agent');
        $peter = $this->user('Peter', 'Agent');
        $jennyBooking = $this->booking('RR-1007', $jenny, 'Jenny Customer');
        $peterBooking = $this->booking('RR-1008', $peter, 'Peter Customer');

        $this->actingAs($jenny)->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonFragment(['booking_no' => 'RR-1007'])
            ->assertJsonMissing(['booking_no' => 'RR-1008']);

        $this->actingAs($peter)->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonFragment(['booking_no' => 'RR-1008'])
            ->assertJsonMissing(['booking_no' => 'RR-1007']);

        $this->actingAs($peter)->patchJson('/api/crm/bookings/'.$jennyBooking, [
            'customer_name' => 'Should Not Save',
        ])->assertForbidden();

        $this->actingAs($jenny)->patchJson('/api/crm/bookings/'.$jennyBooking, [
            'customer_name' => 'Jenny Edited',
            'agent_name' => 'Peter',
        ])->assertOk()->assertJsonPath('agent_name', 'Jenny');

        $this->assertDatabaseHas('bookings', ['id' => $jennyBooking, 'customer_name' => 'Jenny Edited', 'agent_name' => 'Jenny']);
        $this->actingAs($jenny)->deleteJson('/api/crm/bookings/'.$jennyBooking)->assertForbidden();
        $this->assertDatabaseHas('bookings', ['id' => $jennyBooking]);
    }

    public function test_super_admin_arfa_and_finance_see_all_bookings(): void
    {
        $jenny = $this->user('Jenny', 'Agent');
        $peter = $this->user('Peter', 'Agent');
        $this->booking('RR-1007', $jenny, 'Jenny Customer');
        $this->booking('RR-1008', $peter, 'Peter Customer');

        foreach ([
            $this->user('Super User', 'Super Admin'),
            $this->user('Arfa Malik', 'Super Admin'),
            $this->user('Finance Team', 'Finance Team'),
        ] as $user) {
            $this->actingAs($user)->getJson('/api/bookings')
                ->assertOk()
                ->assertJsonFragment(['booking_no' => 'RR-1007'])
                ->assertJsonFragment(['booking_no' => 'RR-1008']);
        }
    }

    public function test_agent_esign_is_scoped_to_own_booking_and_email_resend(): void
    {
        $jenny = $this->user('Jenny', 'Agent');
        $peter = $this->user('Peter', 'Agent');
        $jennyBooking = $this->booking('RR-1007', $jenny, 'Jenny Customer');
        $peterBooking = $this->booking('RR-1008', $peter, 'Peter Customer');
        $jennyDoc = $this->esign($jennyBooking, 'jenny.customer@example.test');
        $peterDoc = $this->esign($peterBooking, 'peter.customer@example.test');

        $this->actingAs($jenny)->getJson('/api/esign/documents')
            ->assertOk()
            ->assertJsonFragment(['id' => $jennyDoc->id])
            ->assertJsonMissing(['id' => $peterDoc->id]);

        $this->actingAs($jenny)->postJson('/api/esign/documents/'.$jennyDoc->id.'/email')
            ->assertOk();

        $this->actingAs($peter)->postJson('/api/esign/documents/'.$jennyDoc->id.'/email')
            ->assertForbidden();

        $this->actingAs($peter)->deleteJson('/api/esign/documents/'.$jennyDoc->id)
            ->assertForbidden();
    }

    public function test_agent_cannot_create_payment_link_request_for_another_agents_booking(): void
    {
        $jenny = $this->user('Jenny', 'Agent');
        $peter = $this->user('Peter', 'Agent');
        $jennyBooking = $this->booking('RR-1007', $jenny, 'Jenny Customer');

        $this->actingAs($peter)->postJson('/api/payment-link-requests', [
            'booking_id' => $jennyBooking,
            'customer_name' => 'Jenny Customer',
            'amount' => 50,
            'currency' => 'GBP',
        ])->assertForbidden();

        $this->actingAs($jenny)->postJson('/api/payment-link-requests', [
            'booking_id' => $jennyBooking,
            'customer_name' => 'Jenny Customer',
            'amount' => 50,
            'currency' => 'GBP',
        ])->assertCreated();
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

    private function booking(string $bookingNo, User $agent, string $customerName): int
    {
        return DB::table('bookings')->insertGetId([
            'booking_no' => $bookingNo,
            'customer_name' => $customerName,
            'customer_email' => strtolower(str_replace(' ', '.', $customerName)).'@example.test',
            'customer_phone' => '+447700900000',
            'package_title' => 'Flight',
            'destination' => 'Dubai',
            'booking_date' => now()->toDateString(),
            'departure_date' => now()->addWeek()->toDateString(),
            'agent_name' => $agent->name,
            'services' => 'Flight',
            'status' => 'Inquiry',
            'total_amount' => 100,
            'paid_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function esign(int $bookingId, string $email): EsignDocument
    {
        return EsignDocument::create([
            'booking_id' => $bookingId,
            'document_type' => 'booking_confirmation',
            'recipient_name' => 'Customer',
            'recipient_email' => $email,
            'status' => 'sent',
            'provider' => 'internal',
            'signing_token' => str()->random(64),
            'signing_url' => 'https://example.test/sign/demo',
            'sent_at' => now(),
        ]);
    }
}
