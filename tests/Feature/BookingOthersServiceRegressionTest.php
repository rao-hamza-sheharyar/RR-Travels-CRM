<?php

namespace Tests\Feature;

use App\Models\BookingReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BookingOthersServiceRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_others_requires_description_and_amount(): void
    {
        $payload = $this->payload();

        unset(
            $payload['package_title'],
            $payload['total_amount']
        );

        $this->actingAs($this->user())
            ->postJson('/api/crm/bookings', $payload)
            ->assertJsonValidationErrors([
                'package_title',
                'total_amount',
            ]);
    }

    public function test_others_generates_invoice_and_has_no_passenger_rows(): void
    {
        Storage::fake('local');

        $response = $this->actingAs($this->user())
            ->postJson(
                '/api/crm/bookings',
                $this->payload()
            )
            ->assertCreated();

        $id = (int) $response->json('id');

        $booking = DB::table('bookings')
            ->where('id', $id)
            ->first();

        $receipt = BookingReceipt::where(
            'booking_id',
            $id
        )->firstOrFail();

        $this->assertSame(
            'Others',
            $booking->services
        );

        $this->assertSame(
            'Customer account adjustment',
            $booking->package_title
        );

        $this->assertEqualsWithDelta(
            125.50,
            (float) $booking->total_amount,
            0.001
        );

        $this->assertEqualsWithDelta(
            125.50,
            (float) $booking->sale_price,
            0.001
        );

        $this->assertEqualsWithDelta(
            125.50,
            (float) $receipt->total_amount,
            0.001
        );

        $this->assertSame(
            0,
            DB::table('booking_passengers')
                ->where('booking_id', $id)
                ->count()
        );

        $this->assertNull(
            $booking->flight_supplier
        );

        Storage::disk('local')
            ->assertExists($receipt->pdf_path);
    }

    public function test_others_receipt_contains_description_and_total(): void
    {
        Storage::fake('local');

        $id = (int) $this->actingAs($this->user())
            ->postJson(
                '/api/crm/bookings',
                $this->payload()
            )
            ->assertCreated()
            ->json('id');

        $booking = DB::table('bookings')
            ->where('id', $id)
            ->first();

        $receipt = BookingReceipt::where(
            'booking_id',
            $id
        )->firstOrFail();

        $html = view('receipts.booking', [
            'booking' => $booking,
            'customer' => null,
            'payments' => collect(),
            'passengers' => collect(),
            'receipt' => $receipt,
            'total' => 125.50,
            'paid' => 0,
            'balance' => 125.50,
            'logo' => null,
        ])->render();

        $this->assertStringContainsString(
            'Others',
            $html
        );

        $this->assertStringContainsString(
            'Customer account adjustment',
            $html
        );

        $this->assertStringContainsString(
            'GBP 125.50',
            $html
        );
    }

    public function test_frontend_others_section_is_conditional(): void
    {
        $source = file_get_contents(
            resource_path('js/app.jsx')
        );

        $this->assertStringContainsString(
            'BOOKING_OTHERS_SERVICE_V2_20261007',
            $source
        );

        $this->assertStringContainsString(
            'const hasOthersService',
            $source
        );

        $this->assertStringContainsString(
            "'Others / Account Payment'",
            $source
        );

        $this->assertStringContainsString(
            "['package_title', 'total_amount']",
            $source
        );

        $this->assertStringContainsString(
            '{!hasOthersService && (',
            $source
        );
    }

    private function user(): User
    {
        return User::factory()->create([
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);
    }

    private function payload(): array
    {
        return [
            'booking_date' => '2026-10-07',
            'agent_name' => 'John',
            'booking_brand' => 'RR Travels',
            'services' => 'Others',
            'package_title' => 'Customer account adjustment',
            'total_amount' => 125.50,
            'customer_name' => 'Others Test Customer',
            'customer_email' => 'others-test@example.com',
            'customer_phone' => '+447700900001',
            'source' => 'Google',
            'paying_by' => 'Self',
            'due_date' => '2026-10-07',

            'flight_supplier' => 'Old Supplier',

            'passengers' => [[
                'title' => 'Mr',
                'first_name' => 'Old',
                'surname' => 'Passenger',
                'passenger_type' => 'Adult',
                'total_amount' => 999,
            ]],
        ];
    }
}
