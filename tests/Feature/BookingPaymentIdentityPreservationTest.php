<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BookingPaymentIdentityPreservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_team_payment_only_update_preserves_booking_identity_and_details(): void
    {
        $admin = User::factory()->create([
            'name' => 'Booking Owner',
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $finance = User::factory()->create([
            'name' => 'Finance Tester',
            'role' => 'Finance Team',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $created = $this->actingAs($admin)
            ->postJson('/api/crm/bookings', [
                'booking_date' => '2026-10-01',
                'agent_name' => $admin->name,
                'booking_brand' => 'RR Travels',
                'services' => 'Flight',
                'customer_name' => 'Protected Client Name',
                'customer_email' => 'protected@example.com',
                'customer_phone' => '+447700900999',
                'customer_address' => '10 Test Street',
                'customer_city' => 'London',
                'postal_code' => 'SW1A 1AA',
                'source' => 'Friend',
                'paying_by' => 'Self',
                'due_date' => '2026-10-15',
                'flight_supplier' => 'Brightsun Travels',
                'departure_airport' => 'London Heathrow',
                'destination_airport' => 'Dubai International',
                'via' => 'Direct',
                'flight_type' => 'Return',
                'departure_date' => '2026-11-01',
                'return_date' => '2026-11-10',
                'cabin_class' => 'Economy',
                'airline' => 'Emirates',
                'pnr' => 'NAMEFIX1',
                'gds' => 'Amadeus',
                'pnr_expiry' => '2026-10-20',
                'fare_expiry' => '2026-10-20',
                'ticket_cost' => 300,
                'supplier_payable' => 300,
                'basic_cost' => 0,
                'tax_cost' => 0,
                'apc_cost' => 0,
                'safi_cost' => 0,
                'additional_expenses' => 0,
                'bank_fee' => 0,
                'card_fee' => 0,
                'apc_payable' => 0,
                'misc_fee' => 0,
                'sale_price' => 500,
                'passenger_title' => 'Mr',
                'passenger_first_name' => 'Protected',
                'passenger_surname' => 'Client',
                'passenger_type' => 'Adult',
                'passenger_flight_total' => 500,
                'passenger_hotel_total' => 0,
                'passenger_cab_total' => 0,
                'passenger_fee' => 0,
                'passenger_total' => 500,
                'payment_rows' => [],
            ])
            ->assertCreated();

        $bookingId = (int) $created->json('id');

        $before = DB::table('bookings')
            ->where('id', $bookingId)
            ->first();

        $this->actingAs($finance)
            ->patchJson(
                '/api/crm/bookings/'.$bookingId,
                [
                    'payment_rows' => [
                        [
                            'method' => 'Cash',
                            'amount' => 160,
                            'payment_date' => '2026-10-06',
                            'reference_note' =>
                                'Finance Team payment test',
                        ],
                    ],
                ]
            )
            ->assertOk()
            ->assertJsonPath(
                'customer_name',
                'Protected Client Name'
            );

        $after = DB::table('bookings')
            ->where('id', $bookingId)
            ->first();

        $this->assertSame(
            'Protected Client Name',
            $after->customer_name
        );

        $this->assertSame(
            $before->customer_email,
            $after->customer_email
        );

        $this->assertSame(
            $before->customer_phone,
            $after->customer_phone
        );

        $this->assertSame(
            $before->booking_no,
            $after->booking_no
        );

        $this->assertSame(
            $before->booking_date,
            $after->booking_date
        );

        $this->assertSame(
            $before->departure_date,
            $after->departure_date
        );

        $this->assertSame(
            $before->status,
            $after->status
        );

        $this->assertEqualsWithDelta(
            (float) $before->total_amount,
            (float) $after->total_amount,
            0.001
        );

        $this->assertEqualsWithDelta(
            (float) $before->sale_price,
            (float) $after->sale_price,
            0.001
        );

        $this->assertDatabaseHas(
            'booking_payment_rows',
            [
                'booking_id' => $bookingId,
                'method' => 'Cash',
                'amount' => 160,
            ]
        );

        $this->assertEqualsWithDelta(
            160,
            (float) $after->paid_amount,
            0.001
        );

        $this->assertNotSame(
            'Walk-in Customer',
            $after->customer_name
        );
    }

    public function test_partial_booking_patch_does_not_create_unsubmitted_defaults(): void
    {
        $controller = app(
            \App\Http\Controllers\CrmController::class
        );

        $method = new \ReflectionMethod(
            $controller,
            'normalizeBooking'
        );

        $result = $method->invoke(
            $controller,
            [
                'services' => 'Visa',
            ],
            null,
            true
        );

        $this->assertArrayNotHasKey(
            'customer_name',
            $result
        );

        $this->assertArrayNotHasKey(
            'booking_no',
            $result
        );

        $this->assertArrayNotHasKey(
            'booking_date',
            $result
        );

        $this->assertArrayNotHasKey(
            'status',
            $result
        );

        $this->assertArrayNotHasKey(
            'sale_price',
            $result
        );

        $this->assertArrayNotHasKey(
            'total_amount',
            $result
        );
    }
}
