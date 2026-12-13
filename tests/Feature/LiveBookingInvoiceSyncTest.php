<?php

namespace Tests\Feature;

use App\Models\BookingReceipt;
use App\Models\User;
use App\Services\BookingReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class LiveBookingInvoiceSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_invoice_url_loads_the_navigation_fix_before_the_crm_module(): void
    {
        $this->get('/finance/invoices')
            ->assertOk()
            ->assertSee('/js/finance-invoice-navigation-v1.js', false);

        $script = file_get_contents(public_path('js/finance-invoice-navigation-v1.js'));

        $this->assertStringContainsString('RR_FINANCE_INVOICE_NAVIGATION_V1', $script);
        $this->assertStringContainsString("const invoicePath = '/finance/invoices'", $script);
        $this->assertStringContainsString("event?.type === 'crm-route-changed'", $script);
        $this->assertStringContainsString('invoiceButton.click()', $script);
    }

    public function test_booking_update_refreshes_same_receipt_and_invoice_without_duplicates(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');

        $bookingId = (int) $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->bookingPayload())
            ->assertCreated()
            ->json('id');

        $bookingNo = (string) DB::table('bookings')->where('id', $bookingId)->value('booking_no');
        $receiptBefore = BookingReceipt::where('booking_id', $bookingId)->firstOrFail();
        $invoiceBefore = DB::table('payments')->where('booking_no', $bookingNo)->first();
        $this->assertNotNull($invoiceBefore);

        $payload = $this->bookingPayload();
        $payload['customer_name'] = 'Updated Receipt Customer';
        $payload['customer_email'] = 'updated-receipt@example.com';
        $payload['customer_phone'] = '+447861575050';
        $payload['destination_airport'] = 'Dubai International';
        $payload['airline'] = 'Emirates';
        $payload['sale_price'] = 600.50;
        $payload['passenger_flight_total'] = 600.50;
        $payload['payment_rows'][0]['amount'] = 250.25;

        $this->actingAs($admin)
            ->patchJson('/api/crm/bookings/'.$bookingId, $payload)
            ->assertOk()
            ->assertJsonPath('documents_synced', true)
            ->assertJsonPath('receipt_no', $receiptBefore->receipt_no)
            ->assertJsonPath('invoice_no', $invoiceBefore->invoice_no);

        $receiptAfter = BookingReceipt::where('booking_id', $bookingId)->firstOrFail();
        $invoiceAfter = DB::table('payments')->where('booking_no', $bookingNo)->first();

        $this->assertSame(1, BookingReceipt::where('booking_id', $bookingId)->count());
        $this->assertSame(1, DB::table('payments')->where('booking_no', $bookingNo)->count());
        $this->assertSame($receiptBefore->id, $receiptAfter->id);
        $this->assertSame($receiptBefore->receipt_no, $receiptAfter->receipt_no);
        $this->assertSame($invoiceBefore->id, $invoiceAfter->id);
        $this->assertSame($invoiceBefore->invoice_no, $invoiceAfter->invoice_no);
        $this->assertEquals(600.50, (float) $receiptAfter->total_amount);
        $this->assertEquals(250.25, (float) $receiptAfter->paid_amount);
        $this->assertEquals(350.25, (float) $receiptAfter->balance_amount);
        $this->assertSame('Updated Receipt Customer', $invoiceAfter->customer_name);
        $this->assertSame('updated-receipt@example.com', $invoiceAfter->customer_email);
        $this->assertSame('+447861575050', $invoiceAfter->customer_phone);
        $this->assertSame('Dubai International', $invoiceAfter->destination_airport);
        $this->assertSame('Emirates', $invoiceAfter->airline);
        $this->assertEquals(600.50, (float) $invoiceAfter->amount);
        $this->assertEquals(250.25, (float) $invoiceAfter->amount_paid);
        $this->assertSame('Pending', $invoiceAfter->status);
        Storage::disk('local')->assertExists($receiptAfter->pdf_path);
    }

    public function test_receipt_uses_latest_booking_contact_over_stale_customer_profile(): void
    {
        $service = app(BookingReceiptService::class);
        $method = new ReflectionMethod($service, 'receiptCustomer');
        $method->setAccessible(true);

        $contact = $method->invoke(
            $service,
            (object) [
                'customer_name' => 'Latest Booking Customer',
                'customer_phone' => '+447861575050',
                'customer_email' => 'latest@example.com',
            ],
            (object) [
                'name' => 'Old Customer Profile',
                'phone' => '+000',
                'email' => 'old@example.com',
            ],
        );

        $this->assertSame('Latest Booking Customer', $contact->name);
        $this->assertSame('+447861575050', $contact->phone);
        $this->assertSame('latest@example.com', $contact->email);
    }

    public function test_receipt_pdf_view_disables_browser_cache(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');

        $bookingId = (int) $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->bookingPayload())
            ->assertCreated()
            ->json('id');

        $receipt = BookingReceipt::where('booking_id', $bookingId)->firstOrFail();
        $response = $this->actingAs($admin)->get('/api/booking-receipts/'.$receipt->id.'/view');

        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
    }

    public function test_invoice_still_updates_when_receipt_pdf_regeneration_fails(): void
    {
        Storage::fake('local');
        $admin = $this->user('Admin');

        $bookingId = (int) $this->actingAs($admin)
            ->postJson('/api/crm/bookings', $this->bookingPayload())
            ->assertCreated()
            ->json('id');

        $bookingNo = (string) DB::table('bookings')->where('id', $bookingId)->value('booking_no');
        $invoiceBefore = DB::table('payments')->where('booking_no', $bookingNo)->first();
        $this->assertNotNull($invoiceBefore);

        $this->mock(BookingReceiptService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('generate')->twice()->andThrow(new RuntimeException('PDF engine unavailable'));
        });

        $payload = $this->bookingPayload();
        $payload['customer_name'] = 'Saved Despite PDF Failure';
        $payload['sale_price'] = 700;
        $payload['passenger_flight_total'] = 700;
        $payload['payment_rows'][0]['amount'] = 300;

        $this->actingAs($admin)
            ->patchJson('/api/crm/bookings/'.$bookingId, $payload)
            ->assertOk()
            ->assertJsonPath('documents_synced', false)
            ->assertJsonPath('document_warning', 'Booking was updated, but its receipt/invoice could not be refreshed automatically. A Super Admin can repair the booking documents.');

        $invoiceAfter = DB::table('payments')->where('booking_no', $bookingNo)->first();

        $this->assertSame($invoiceBefore->id, $invoiceAfter->id);
        $this->assertSame($invoiceBefore->invoice_no, $invoiceAfter->invoice_no);
        $this->assertSame('Saved Despite PDF Failure', $invoiceAfter->customer_name);
        $this->assertEquals(700.00, (float) $invoiceAfter->amount);
        $this->assertEquals(300.00, (float) $invoiceAfter->amount_paid);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function bookingPayload(): array
    {
        return [
            'booking_date' => '2026-06-19',
            'agent_name' => 'John',
            'booking_brand' => 'RR Travels',
            'services' => 'Flight',
            'customer_name' => 'Receipt Customer',
            'customer_email' => 'receipt@example.com',
            'customer_phone' => '+447700900888',
            'source' => 'Newsletter',
            'paying_by' => 'Self',
            'due_date' => '2026-07-01',
            'flight_supplier' => 'Brightsun Travels',
            'departure_airport' => 'London Heathrow',
            'destination_airport' => 'Casablanca',
            'via' => 'Direct',
            'flight_type' => 'Return',
            'departure_date' => '2026-07-12',
            'return_date' => '2026-07-26',
            'cabin_class' => 'Economy',
            'airline' => 'Royal Air Maroc',
            'pnr' => 'REC123',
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
            'passenger_first_name' => 'Receipt',
            'passenger_surname' => 'Customer',
            'passenger_type' => 'Adult',
            'passenger_flight_total' => 444.97,
            'passenger_hotel_total' => 0,
            'passenger_cab_total' => 0,
            'passenger_fee' => 0,
            'payment_rows' => [[
                'method' => 'Cash',
                'amount' => 100.12,
                'payment_date' => '2026-06-19',
                'payment_reference' => 'safe-reference',
            ]],
        ];
    }
}
