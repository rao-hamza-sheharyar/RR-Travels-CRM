<?php

namespace Tests\Feature;

use App\Models\BookingReceipt;
use App\Models\User;
use App\Services\BookingReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class BookingReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_generates_one_pending_receipt_visible_to_admin_and_agent(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');

        $response = $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->bookingPayload())
            ->assertCreated();

        $bookingId = (int) $response->json('id');
        $receipt = BookingReceipt::where('booking_id', $bookingId)->firstOrFail();

        $this->assertSame('REC-1001', $receipt->receipt_no);
        $this->assertSame('pending', $receipt->status);
        $this->assertSame('444.97', $receipt->total_amount);
        $this->assertSame('100.12', $receipt->paid_amount);
        $this->assertSame('344.85', $receipt->balance_amount);
        Storage::disk('local')->assertExists($receipt->pdf_path);

        $this->actingAs($admin)->getJson('/api/booking-receipts')
            ->assertOk()
            ->assertJsonPath('0.receipt_no', 'REC-1001')
            ->assertJsonPath('0.document_type', 'Booking Receipt')
            ->assertJsonPath('0.booking_no', $response->json('booking_no'));

        $this->actingAs($admin)->get('/api/booking-receipts/'.$receipt->id.'/view')->assertOk();
        $this->actingAs($admin)->get('/api/booking-receipts/'.$receipt->id.'/download')->assertDownload($receipt->receipt_no.'.pdf');

        $this->actingAs($this->user('Agent'))->getJson('/api/booking-receipts')->assertOk();
        $this->actingAs($this->user('Visa Officer'))->getJson('/api/booking-receipts')->assertForbidden();
    }

    public function test_super_admin_regeneration_updates_same_receipt_without_duplicate(): void
    {
        Storage::fake('local');
        $admin = $this->user('Super Admin');
        $bookingId = (int) $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->bookingPayload())
            ->assertCreated()
            ->json('id');
        $receipt = BookingReceipt::where('booking_id', $bookingId)->firstOrFail();

        $this->actingAs($admin)
            ->postJson('/api/booking-receipts/'.$receipt->id.'/regenerate')
            ->assertOk()
            ->assertJsonPath('receipt_no', $receipt->receipt_no);

        $this->assertSame(1, BookingReceipt::where('booking_id', $bookingId)->count());
    }

    public function test_booking_still_saves_when_receipt_generation_fails(): void
    {
        $admin = $this->user('Admin');
        $this->mock(BookingReceiptService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('generate')->once()->andThrow(new RuntimeException('PDF engine unavailable'));
        });

        $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->bookingPayload())
            ->assertCreated()
            ->assertJsonPath('receipt_warning', 'Receipt generation failed. A Super Admin can regenerate it from Pending receipts.');

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_visa_booking_receipt_is_service_aware_and_keeps_all_passengers(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');

        $response = $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->visaBookingPayload())
            ->assertCreated();

        $bookingId = (int) $response->json('id');
        $receipt = BookingReceipt::where('booking_id', $bookingId)->firstOrFail();
        $booking = DB::table('bookings')->where('id', $bookingId)->first();
        $passengers = DB::table('booking_passengers')->where('booking_id', $bookingId)->orderBy('id')->get();
        $payments = DB::table('booking_payment_rows')->where('booking_id', $bookingId)->orderBy('id')->get();

        $this->assertSame('150.00', $receipt->total_amount);
        $this->assertSame('150.00', $receipt->paid_amount);
        $this->assertSame('0.00', $receipt->balance_amount);
        $this->assertSame('150.00', DB::table('bookings')->where('id', $bookingId)->value('total_amount'));
        $this->assertSame(2, $passengers->count());
        $this->assertSame('Mr', $passengers->first()->title);
        $this->assertSame('Mrs', $passengers->last()->title);

        $html = view('receipts.booking', [
            'booking' => $booking,
            'customer' => null,
            'payments' => $payments,
            'passengers' => $passengers,
            'receipt' => $receipt,
            'total' => 150.00,
            'paid' => 150.00,
            'balance' => 0.00,
            'logo' => null,
        ])->render();

        $this->assertStringContainsString('Booking &amp; Visa Details', $html);
        $this->assertStringContainsString('Sweden', $html);
        $this->assertStringContainsString('GBP 150.00', $html);
        $this->assertStringContainsString('Passenger Summary:</strong> 2 Adults', $html);
        $this->assertStringContainsString('>1 Adult</td>', $html);
        $this->assertStringContainsString('Mr Samra Farooq', $html);
        $this->assertStringContainsString('Mrs Sara Farooq', $html);
        $this->assertStringNotContainsString('Booking &amp; Flight Details', $html);
        $this->assertStringNotContainsString('<strong>Airline</strong>', $html);
    }
    public function test_flight_only_booking_ignores_hidden_visa_validation_fields(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');
        $payload = $this->bookingPayload();
        $payload['services'] = 'Flight';
        $payload['visa_applicants'] = 0;
        $payload['visa_destination_country'] = '';
        $payload['visa_type'] = '';
        $payload['visa_purpose'] = '';
        $payload['visa_expected_travel_date'] = '';
        $payload['visa_processing_type'] = '';
        $payload['visa_total_amount'] = 0;

        $response = $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $payload)
            ->assertCreated();

        $booking = DB::table('bookings')->where('id', $response->json('id'))->first();
        $this->assertSame('Flight', $booking->services);
        $this->assertNull($booking->visa_applicants);
        $this->assertNull($booking->visa_destination_country);
    }

    public function test_visa_booking_still_requires_applicant_count(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');
        $payload = $this->visaBookingPayload();
        unset($payload['visa_applicants']);

        $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $payload)
            ->assertJsonValidationErrors('visa_applicants');
    }

    public function test_combined_flight_visa_booking_requires_both_selected_groups(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');

        $missingVisa = $this->bookingPayload();
        $missingVisa['services'] = 'Flight, Visa';
        unset($missingVisa['visa_applicants']);

        $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $missingVisa)
            ->assertJsonValidationErrors('visa_applicants');

        $missingFlight = $this->visaBookingPayload();
        $missingFlight['services'] = 'Flight, Visa';

        $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $missingFlight)
            ->assertJsonValidationErrors('flight_supplier');
    }

    public function test_editing_visa_booking_to_flight_stops_visa_validation(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');
        $bookingId = (int) $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->visaBookingPayload())
            ->assertCreated()
            ->json('id');

        $payload = $this->bookingPayload();
        $payload['services'] = 'Flight';
        $payload['visa_applicants'] = 0;
        $payload['visa_destination_country'] = '';
        $payload['visa_type'] = '';
        $payload['visa_purpose'] = '';
        $payload['visa_expected_travel_date'] = '';
        $payload['visa_processing_type'] = '';
        $payload['visa_total_amount'] = 0;

        $this->actingAs($admin)
            ->putJson('/api/crm/bookings/'.$bookingId, $payload)
            ->assertOk()
            ->assertJsonPath('services', 'Flight');

        $booking = DB::table('bookings')->where('id', $bookingId)->first();
        $this->assertSame('Flight', $booking->services);
        $this->assertNull($booking->visa_applicants);
        $this->assertNull($booking->visa_destination_country);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'subscription' => 'active', 'status' => 'Active']);
    }

    private function visaBookingPayload(): array
    {
        return [
            'booking_date' => '2026-07-02', 'agent_name' => 'Arfa Malik', 'booking_brand' => 'RR Travels',
            'services' => 'Visa', 'customer_name' => 'Samra Farooq', 'customer_email' => 'farooqsami7797@gmail.com',
            'customer_phone' => '+44 7949 297525', 'customer_address' => '361 Eton Road', 'customer_city' => 'Ilford, London',
            'postal_code' => 'IG12UN', 'source' => 'Google', 'paying_by' => 'Self', 'due_date' => '2026-07-02',
            'visa_destination_country' => 'Sweden', 'visa_type' => 'Schengen C type', 'visa_applicants' => 2,
            'visa_purpose' => 'Tourism', 'visa_entry_type' => 'Multiple Entry', 'visa_validity' => '6 months',
            'visa_expected_travel_date' => '2026-07-22', 'visa_documents_submission_date' => '2026-07-28',
            'visa_processing_type' => 'Normal', 'visa_supplier' => 'Vfs Sweden', 'visa_supplier_agent' => 'Sweden Embassy',
            'visa_appointment_date' => '2026-07-07', 'visa_submission_date' => '2026-07-07', 'visa_total_amount' => 150,
            'passengers' => [[
                'title' => 'Mr', 'first_name' => 'Samra', 'surname' => 'Farooq', 'passenger_type' => 'Adult',
                'flight_amount' => 0, 'hotel_amount' => 0, 'cab_amount' => 0, 'fee_amount' => 0, 'total_amount' => 75,
            ], [
                'title' => 'Mrs', 'first_name' => 'Sara', 'surname' => 'Farooq', 'passenger_type' => 'Adult',
                'flight_amount' => 0, 'hotel_amount' => 0, 'cab_amount' => 0, 'fee_amount' => 0, 'total_amount' => 75,
            ]],
            'payment_rows' => [[
                'method' => 'Bank Transfer', 'amount' => '50.00', 'payment_date' => '2026-07-02', 'reference_note' => 'Deposit',
            ], [
                'method' => 'Bank Transfer', 'amount' => '100.00', 'payment_date' => '2026-07-02', 'reference_note' => 'Full payment',
            ]],
        ];
    }
    private function bookingPayload(): array
    {
        return [
            'booking_date' => '2026-06-19', 'agent_name' => 'John', 'booking_brand' => 'RR Travels',
            'services' => 'Flight', 'customer_name' => 'Receipt Customer', 'customer_email' => 'receipt@example.com',
            'customer_phone' => '+447700900888', 'source' => 'Newsletter', 'paying_by' => 'Self',
            'due_date' => '2026-07-01', 'flight_supplier' => 'Brightsun Travels',
            'departure_airport' => 'London Heathrow', 'destination_airport' => 'Casablanca', 'via' => 'Direct',
            'flight_type' => 'Return', 'departure_date' => '2026-07-12', 'return_date' => '2026-07-26',
            'cabin_class' => 'Economy', 'airline' => 'Royal Air Maroc', 'pnr' => 'REC123', 'gds' => 'Amadeus',
            'pnr_expiry' => '2026-06-25', 'fare_expiry' => '2026-06-25',
            'basic_cost' => 300, 'tax_cost' => 100, 'apc_cost' => 0, 'safi_cost' => 0,
            'bank_fee' => 0, 'card_fee' => 0, 'apc_payable' => 0, 'misc_fee' => 0, 'sale_price' => 444.97,
            'passenger_title' => 'Mr', 'passenger_first_name' => 'Receipt', 'passenger_surname' => 'Customer',
            'passenger_type' => 'Adult', 'passenger_flight_total' => 444.97, 'passenger_hotel_total' => 0,
            'passenger_cab_total' => 0, 'passenger_fee' => 0,
            'payment_rows' => [[
                'method' => 'Credit Card', 'amount' => '100.12', 'payment_date' => '2026-06-19',
                'card_holder_name' => 'Receipt Customer', 'card_number' => '4111111111111234',
                'card_expiry_month' => 12, 'card_expiry_year' => 2030, 'cvc' => '123',
                'payment_reference' => 'safe-reference',
            ]],
        ];
    }
}
