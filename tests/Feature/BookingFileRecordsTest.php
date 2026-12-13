<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BookingFileRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_editor_loads_the_isolated_file_panel_without_frontend_rebuild(): void
    {
        $finance = $this->user('Finance Team');

        $this->actingAs($finance)
            ->get('/finance/bookings?booking_id=18')
            ->assertOk()
            ->assertSee('/js/booking-files-panel-v1.js?v=20260718', false);
    }

    public function test_uploaded_file_is_visible_only_inside_its_booking(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');
        $firstBooking = $this->createBooking($admin, 'FIRST001');
        $secondBooking = $this->createBooking($admin, 'SECOND02');

        $response = $this->actingAs($admin)->post('/api/bookings/'.$firstBooking.'/files', [
            'category' => 'Customer Invoice',
            'title' => 'Customer invoice record',
            'notes' => 'Paid customer invoice copy',
            'file' => UploadedFile::fake()->create('customer-invoice.pdf', 120, 'application/pdf'),
        ]);

        $response->assertCreated()
            ->assertJsonPath('booking_id', $firstBooking)
            ->assertJsonPath('category', 'Customer Invoice')
            ->assertJsonPath('original_name', 'customer-invoice.pdf');

        $this->actingAs($admin)
            ->getJson('/api/bookings/'.$firstBooking.'/files')
            ->assertOk()
            ->assertJsonCount(1, 'files')
            ->assertJsonPath('files.0.booking_id', $firstBooking);

        $this->actingAs($admin)
            ->getJson('/api/bookings/'.$secondBooking.'/files')
            ->assertOk()
            ->assertJsonCount(0, 'files');

        $storedPath = (string) DB::table('booking_files')->where('booking_id', $firstBooking)->value('file_path');
        Storage::disk('local')->assertExists($storedPath);
    }

    public function test_agent_cannot_access_another_agents_booking_files(): void
    {
        Storage::fake('local');
        $firstAgent = $this->user('Agent', 'First Agent');
        $secondAgent = $this->user('Agent', 'Second Agent');
        $secondBooking = $this->createBooking($secondAgent, 'AGENT002');

        $this->actingAs($firstAgent)
            ->getJson('/api/bookings/'.$secondBooking.'/files')
            ->assertForbidden();

        $this->actingAs($firstAgent)
            ->post('/api/bookings/'.$secondBooking.'/files', [
                'category' => 'Customer Invoice',
                'file' => UploadedFile::fake()->create('wrong-booking.pdf', 20, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('booking_files', 0);
    }

    public function test_only_super_admin_can_delete_a_booking_file_and_stored_copy(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');
        $superAdmin = $this->user('Super Admin');
        $bookingId = $this->createBooking($admin, 'DELETE01');

        $fileId = (int) $this->actingAs($admin)->post('/api/bookings/'.$bookingId.'/files', [
            'category' => 'Payment Proof',
            'file' => UploadedFile::fake()->create('payment-proof.jpg', 20, 'image/jpeg'),
        ])->assertCreated()->json('id');

        $storedPath = (string) DB::table('booking_files')->where('id', $fileId)->value('file_path');
        Storage::disk('local')->assertExists($storedPath);

        $this->actingAs($admin)->deleteJson('/api/booking-files/'.$fileId)->assertForbidden();
        $this->assertDatabaseHas('booking_files', ['id' => $fileId]);

        $this->actingAs($superAdmin)
            ->deleteJson('/api/booking-files/'.$fileId)
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('booking_files', ['id' => $fileId]);
        Storage::disk('local')->assertMissing($storedPath);
    }

    private function user(string $role, ?string $name = null): User
    {
        return User::factory()->create([
            'name' => $name ?: $role.' User',
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function createBooking(User $user, string $pnr): int
    {
        return (int) $this->actingAs($user)
            ->postJson('/api/crm/bookings', $this->bookingPayload($pnr))
            ->assertCreated()
            ->json('id');
    }

    private function bookingPayload(string $pnr): array
    {
        return [
            'booking_date' => '2026-07-18',
            'agent_name' => 'Booking Agent',
            'booking_brand' => 'RR Travels',
            'services' => 'Flight',
            'customer_name' => 'Booking File Customer '.$pnr,
            'customer_email' => strtolower($pnr).'@example.com',
            'customer_phone' => '+447700900111',
            'source' => 'Friend',
            'paying_by' => 'Self',
            'due_date' => '2026-07-25',
            'flight_supplier' => 'Brightsun Travels',
            'departure_airport' => 'London Heathrow',
            'destination_airport' => 'Dubai International',
            'via' => 'Direct',
            'flight_type' => 'Return',
            'departure_date' => '2026-08-10',
            'return_date' => '2026-08-20',
            'cabin_class' => 'Economy',
            'airline' => 'Emirates',
            'pnr' => $pnr,
            'gds' => 'Amadeus',
            'pnr_expiry' => '2026-07-22',
            'fare_expiry' => '2026-07-22',
            'basic_cost' => 300,
            'tax_cost' => 100,
            'apc_cost' => 0,
            'safi_cost' => 0,
            'bank_fee' => 0,
            'card_fee' => 0,
            'apc_payable' => 0,
            'misc_fee' => 0,
            'sale_price' => 450,
            'passenger_title' => 'Mr',
            'passenger_first_name' => 'Booking',
            'passenger_surname' => 'Customer',
            'passenger_type' => 'Adult',
            'passenger_flight_total' => 450,
            'passenger_hotel_total' => 0,
            'passenger_cab_total' => 0,
            'passenger_fee' => 0,
            'payment_rows' => [[
                'method' => 'Bank Transfer',
                'amount' => 100,
                'payment_date' => '2026-07-18',
                'payment_reference' => 'booking-file-test',
            ]],
        ];
    }
}
