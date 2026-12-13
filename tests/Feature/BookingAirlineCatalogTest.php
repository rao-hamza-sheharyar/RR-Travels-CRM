<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BookingAirlineCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_crm_shell_loads_worldwide_airline_catalog_without_a_vite_build(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('/js/booking-airline-catalog-v1.js', false);

        $script = file_get_contents(public_path('js/booking-airline-catalog-v1.js'));

        $this->assertIsString($script);
        $this->assertStringContainsString("['Pegasus Airlines', 'PC']", $script);
        $this->assertStringContainsString('airline-iata-code@1.0.6/airline_ver_3.json', $script);
        $this->assertStringContainsString('Other / Custom airline', $script);
        $this->assertStringContainsString("new MutationObserver(scheduleUpgrade)", $script);
        $this->assertStringContainsString("dispatchEvent(new Event('change', {bubbles: true}))", $script);
    }

    public function test_pegasus_and_custom_airline_names_save_without_a_server_error(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $payload = $this->bookingPayload('Pegasus Airlines');
        $bookingId = (int) $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $payload)
            ->assertCreated()
            ->assertJsonPath('airline', 'Pegasus Airlines')
            ->json('id');

        $this->assertSame('Pegasus Airlines', DB::table('bookings')->where('id', $bookingId)->value('airline'));

        $payload['airline'] = 'Regional Charter Airways';
        $payload['customer_email'] = 'custom-airline@example.com';

        $this->actingAs($admin)
            ->patchJson('/api/crm/bookings/'.$bookingId, $payload)
            ->assertOk()
            ->assertJsonPath('airline', 'Regional Charter Airways');

        $bookingNo = DB::table('bookings')->where('id', $bookingId)->value('booking_no');
        $this->assertSame('Regional Charter Airways', DB::table('bookings')->where('id', $bookingId)->value('airline'));
        $this->assertSame('Regional Charter Airways', DB::table('payments')->where('booking_no', $bookingNo)->value('airline'));
    }

    private function bookingPayload(string $airline): array
    {
        return [
            'booking_date' => '2026-07-23',
            'agent_name' => 'Peter',
            'booking_brand' => 'RR Travels',
            'services' => 'Flight',
            'customer_name' => 'Airline Catalog Customer',
            'customer_email' => 'airline-catalog@example.com',
            'customer_phone' => '+447700900999',
            'source' => 'Google',
            'paying_by' => 'Self',
            'due_date' => '2026-08-01',
            'flight_supplier' => 'Airline',
            'departure_airport' => 'London Stansted',
            'destination_airport' => 'Istanbul Sabiha Gokcen',
            'via' => 'Direct',
            'flight_type' => 'Return',
            'departure_date' => '2026-08-10',
            'return_date' => '2026-08-20',
            'cabin_class' => 'Economy',
            'airline' => $airline,
            'pnr' => 'PC1234',
            'gds' => 'Web',
            'pnr_expiry' => '2026-07-30',
            'fare_expiry' => '2026-07-30',
            'basic_cost' => 300,
            'tax_cost' => 90,
            'apc_cost' => 0,
            'safi_cost' => 0,
            'bank_fee' => 0,
            'card_fee' => 0,
            'apc_payable' => 0,
            'misc_fee' => 0,
            'sale_price' => 450,
            'passenger_title' => 'Mr',
            'passenger_first_name' => 'Airline',
            'passenger_surname' => 'Customer',
            'passenger_type' => 'Adult',
            'passenger_flight_total' => 450,
            'passenger_hotel_total' => 0,
            'passenger_cab_total' => 0,
            'passenger_fee' => 0,
            'payment_rows' => [[
                'method' => 'Bank Transfer',
                'amount' => 100,
                'payment_date' => '2026-07-23',
                'payment_reference' => 'airline-catalog-test',
            ]],
        ];
    }
}
