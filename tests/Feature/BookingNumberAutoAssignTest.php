<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BookingNumberAutoAssignTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_number_is_auto_assigned_when_all_required_fields_are_complete(): void
    {
        $admin = $this->admin();

        DB::table('bookings')->insert([
            'booking_no' => 'RR-1007',
            'customer_name' => 'Existing Customer',
            'package_title' => 'Umrah Package',
            'destination' => 'Jeddah',
            'departure_date' => '2026-09-10',
            'pax' => 2,
            'status' => 'Confirmed',
            'total_amount' => 2500,
            'paid_amount' => 500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->completeBooking([
                'booking_no' => null,
                'customer_name' => 'Sarah Williams',
                'customer_email' => 'sarah@example.com',
                'customer_phone' => '+447700900111',
                'passenger_title' => 'Ms',
                'passenger_first_name' => 'Sarah',
                'passenger_surname' => 'Williams',
            ]))
            ->assertCreated()
            ->assertJsonPath('booking_no', 'RR-1008');

        $this->assertDatabaseHas('bookings', [
            'booking_no' => 'RR-1008',
            'customer_name' => 'Sarah Williams',
        ]);
    }

    public function test_booking_is_rejected_when_starred_fields_are_missing(): void
    {
        $this->actingAs($this->admin())
            ->postJson('/api/crm/bookings', [
                'booking_date' => '2026-06-19',
                'agent_name' => 'Jenny',
                'booking_brand' => 'RR Travels',
                'services' => 'Flight',
                'customer_name' => 'Incomplete Customer',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'customer_email',
                'customer_phone',
                'source',
                'paying_by',
                'due_date',
                'flight_supplier',
                'departure_airport',
                'destination_airport',
                'via',
                'flight_type',
                'departure_date',
                'return_date',
                'cabin_class',
                'airline',
                'pnr',
                'gds',
                'pnr_expiry',
                'fare_expiry',
                'basic_cost',
                'tax_cost',
                'apc_cost',
                'safi_cost',
                'bank_fee',
                'card_fee',
                'apc_payable',
                'misc_fee',
                'passenger_title',
                'passenger_first_name',
                'passenger_surname',
                'passenger_type',
                'passenger_flight_total',
                'passenger_hotel_total',
                'passenger_cab_total',
                'passenger_fee',
            ]);
    }

    public function test_payment_autofills_from_booking_and_syncs_passport_to_customer(): void
    {
        $admin = $this->admin();
        $customerId = DB::table('crm_customers')->insertGetId([
            'name' => 'Cyrus Paddy',
            'phone' => '+447425741864',
            'email' => 'cypad@example.com',
            'city' => 'London',
            'customer_type' => 'Individual',
            'lifetime_value' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $booking = $this->completeBooking([
            'booking_no' => 'RR-1008',
            'customer_id' => $customerId,
            'customer_name' => 'Cyrus Paddy',
            'customer_email' => 'cypad@example.com',
            'customer_phone' => '+447425741864',
            'pnr' => 'RAM123',
            'sale_price' => 444.97,
            'passenger_total' => 444.97,
        ]);
        DB::table('bookings')->insert([
            ...$booking,
            'package_title' => 'Royal Air Maroc Flight',
            'destination' => 'Casablanca',
            'pax' => 1,
            'status' => 'Confirmed',
            'total_amount' => 444.97,
            'paid_amount' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($admin)
            ->postJson('/api/crm/payments', [
                'booking_no' => 'RR-1008',
                'passport_no' => 'GB1234567',
                'status' => 'Pending',
            ])
            ->assertCreated()
            ->assertJsonPath('customer_name', 'Cyrus Paddy')
            ->assertJsonPath('amount', 444.97);

        $invoiceNo = $response->json('invoice_no');
        $this->assertStringStartsWith('INV-'.now('Asia/Karachi')->format('Y').'-', $invoiceNo);
        $this->assertDatabaseHas('payments', [
            'invoice_no' => $invoiceNo,
            'booking_no' => 'RR-1008',
            'passport_no' => 'GB1234567',
            'method' => 'Bank Transfer',
            'status' => 'Pending',
        ]);
        $this->assertDatabaseHas('crm_customers', [
            'id' => $customerId,
            'passport_no' => 'GB1234567',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/crm/payments')
            ->assertOk()
            ->assertJsonPath('0.booking_no', 'RR-1008')
            ->assertJsonPath('0.pnr', 'RAM123')
            ->assertJsonPath('0.departure_airport', 'London Heathrow')
            ->assertJsonPath('0.destination_airport', 'Casablanca')
            ->assertJsonPath('0.passport_no', 'GB1234567');
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function completeBooking(array $overrides = []): array
    {
        return array_replace([
            'booking_no' => null,
            'booking_date' => '2026-06-19',
            'agent_name' => 'Jenny',
            'booking_brand' => 'RR Travels',
            'services' => 'Flight',
            'customer_name' => 'Walk-in Customer',
            'customer_email' => 'customer@example.com',
            'customer_phone' => '+447700900222',
            'customer_address' => '116 Windsor Road',
            'customer_city' => 'Ilford',
            'postal_code' => 'IG1 1HQ',
            'source' => 'Newsletter',
            'paying_by' => 'Self',
            'receipt_mode' => 'Bank Transfer',
            'due_date' => '2026-06-30',
            'flight_supplier' => 'Brightsun Travels',
            'departure_airport' => 'London Heathrow',
            'destination_airport' => 'Casablanca',
            'via' => 'Direct',
            'flight_type' => 'Return',
            'departure_date' => '2026-07-12',
            'return_date' => '2026-07-26',
            'cabin_class' => 'Economy',
            'airline' => 'Royal Air Maroc',
            'pnr' => 'ABC123',
            'gds' => 'Amadeus',
            'pnr_expiry' => '2026-06-25',
            'fare_expiry' => '2026-06-25',
            'basic_cost' => 300,
            'tax_cost' => 100,
            'apc_cost' => 0,
            'safi_cost' => 0,
            'bank_fee' => 0,
            'card_fee' => 0,
            'apc_payable' => 0,
            'misc_fee' => 0,
            'sale_price' => 444.97,
            'passenger_title' => 'Mr',
            'passenger_first_name' => 'Walk-in',
            'passenger_surname' => 'Customer',
            'passenger_type' => 'Adult',
            'passenger_flight_total' => 444.97,
            'passenger_hotel_total' => 0,
            'passenger_cab_total' => 0,
            'passenger_fee' => 0,
            'passenger_total' => 444.97,
        ], $overrides);
    }
}
