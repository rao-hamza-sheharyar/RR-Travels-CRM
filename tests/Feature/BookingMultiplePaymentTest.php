<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BookingMultiplePaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_accepts_multiple_decimal_payments_without_storing_card_secrets(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'subscription' => 'active', 'status' => 'Active']);
        $payload = $this->bookingPayload($admin->name);
        $payload['payment_rows'] = [
            ['method' => 'Cash', 'amount' => '100.12', 'payment_date' => '2026-06-19', 'reference_note' => 'Cash desk'],
            ['method' => 'Cash', 'amount' => '200.50', 'payment_date' => '2026-06-19', 'reference_note' => 'Bank ref 12'],
            [
                'method' => 'Credit Card', 'amount' => '144.35', 'payment_date' => '2026-06-19',
                'card_holder_name' => 'Test Traveller', 'card_number' => '4111111111111234',
                'card_expiry_month' => 12, 'card_expiry_year' => 2030, 'cvc' => '123',
                'payment_reference' => 'processor-ref-1',
            ],
        ];

        $response = $this->actingAs($admin)->postJson('/api/crm/bookings', $payload)->assertCreated();
        $bookingId = (int) $response->json('id');

        $response->assertJsonPath('total_paid', '444.97')
            ->assertJsonPath('remaining_balance', '555.03')
            ->assertJsonPath('payment_rows.2.masked_card', '**** **** **** 1234');
        $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'paid_amount' => 444.97]);
        $this->assertDatabaseHas('booking_payment_rows', [
            'booking_id' => $bookingId,
            'method' => 'Credit Card',
            'amount' => 144.35,
            'card_last4' => '1234',
            'card_holder_name' => 'Test Traveller',
        ]);

        $stored = json_encode(DB::table('booking_payment_rows')->where('booking_id', $bookingId)->get());
        $this->assertStringNotContainsString('4111111111111234', $stored);
        $this->assertStringNotContainsString('"cvc"', $stored);
        $this->assertStringNotContainsString('"cvv"', $stored);
    }

    private function bookingPayload(string $agent): array
    {
        return [
            'booking_date' => '2026-06-19', 'agent_name' => $agent, 'booking_brand' => 'RR Travels',
            'services' => 'Flight', 'customer_name' => 'Multiple Payment Customer',
            'customer_email' => 'multi@example.com', 'customer_phone' => '+447700900777',
            'source' => 'Website', 'paying_by' => 'Self', 'due_date' => '2026-07-01',
            'flight_supplier' => 'Brightsun Travels', 'departure_airport' => 'London Heathrow',
            'destination_airport' => 'Dubai', 'via' => 'Direct', 'flight_type' => 'Return',
            'departure_date' => '2026-07-10', 'return_date' => '2026-07-20', 'cabin_class' => 'Economy',
            'airline' => 'Emirates', 'pnr' => 'MULTI1', 'gds' => 'Amadeus',
            'pnr_expiry' => '2026-06-25', 'fare_expiry' => '2026-06-25',
            'basic_cost' => 700, 'tax_cost' => 100, 'apc_cost' => 0, 'safi_cost' => 0,
            'bank_fee' => 0, 'card_fee' => 0, 'apc_payable' => 0, 'misc_fee' => 0,
            'sale_price' => 1000, 'passenger_title' => 'Mr', 'passenger_first_name' => 'Multiple',
            'passenger_surname' => 'Customer', 'passenger_type' => 'Adult',
            'passenger_flight_total' => 1000, 'passenger_hotel_total' => 0,
            'passenger_cab_total' => 0, 'passenger_fee' => 0,
        ];
    }
}
