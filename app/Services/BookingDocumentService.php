<?php

namespace App\Services;

use App\Models\BookingReceipt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class BookingDocumentService
{
    public function __construct(private readonly BookingReceiptService $receipts)
    {
    }

    public function ensureForBooking(int $bookingId): array
    {
        $booking = DB::table('bookings')->where('id', $bookingId)->first();

        if (! $booking) {
            throw new \RuntimeException('Booking not found.');
        }

        $cipher = app(PersonalDataCipher::class);
        $booking = (object) $cipher->decryptRecursive((array) $booking);
        $beforeReceipt = BookingReceipt::where('booking_id', $bookingId)->first();
        $beforePayment = $this->invoicePaymentFor($booking);
        $passengerCount = Schema::hasTable('booking_passengers')
            ? DB::table('booking_passengers')->where('booking_id', $bookingId)->count()
            : 0;
        $paymentRowsCount = Schema::hasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')->where('booking_id', $bookingId)->count()
            : 0;

        // Keep the invoice database row current even if PDF regeneration later fails.
        $payment = $this->ensureInvoicePayment($booking, $cipher);
        $receipt = $this->receipts->generate($bookingId);

        $receiptPathExists = filled($receipt->pdf_path) && Storage::disk('local')->exists($receipt->pdf_path);
        $invoiceRouteExists = $payment !== null;
        $fixed = ! $beforeReceipt
            || ! filled($beforeReceipt->pdf_path)
            || ! $receiptPathExists
            || ! $beforePayment;

        return [
            'booking_id' => $booking->id,
            'booking_no' => $booking->booking_no,
            'passenger_rows' => $passengerCount,
            'payment_rows' => $paymentRowsCount,
            'pending_receipt_exists' => true,
            'pending_receipt_id' => $receipt->id,
            'receipt_no' => $receipt->receipt_no,
            'receipt_pdf_path' => $receipt->pdf_path,
            'receipt_pdf_exists' => $receiptPathExists,
            'invoice_exists' => $payment !== null,
            'invoice_payment_id' => $payment?->id,
            'invoice_no' => $payment?->invoice_no,
            'invoice_pdf_route_exists' => $invoiceRouteExists,
            'fixed' => $fixed,
        ];
    }

    private function invoicePaymentFor(object $booking): ?object
    {
        if (! Schema::hasTable('payments')) {
            return null;
        }

        $query = DB::table('payments');

        if (Schema::hasColumn('payments', 'booking_id')) {
            $query->where(function ($inner) use ($booking): void {
                $inner->where('booking_id', $booking->id);

                if (Schema::hasColumn('payments', 'booking_no') && filled($booking->booking_no ?? null)) {
                    $inner->orWhere('booking_no', $booking->booking_no);
                }
            });
        } elseif (Schema::hasColumn('payments', 'booking_no')) {
            $query->where('booking_no', $booking->booking_no);
        } else {
            return null;
        }

        return $query->orderByDesc('id')->first();
    }

    private function ensureInvoicePayment(object $booking, PersonalDataCipher $cipher): ?object
    {
        if (! Schema::hasTable('payments')) {
            return null;
        }

        $existing = $this->invoicePaymentFor($booking);
        $paymentRows = Schema::hasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')->where('booking_id', $booking->id)->orderBy('payment_date')->orderBy('id')->get()
            : collect();
        $passengers = Schema::hasTable('booking_passengers')
            ? DB::table('booking_passengers')->where('booking_id', $booking->id)->orderBy('id')->get()
                ->map(fn (object $passenger): object => (object) $cipher->decryptRecursive((array) $passenger))
            : collect();

        $paid = $paymentRows->isNotEmpty()
            ? round((float) $paymentRows->sum(fn ($row) => (float) $row->amount), 2)
            : round((float) ($booking->paid_amount ?? 0), 2);
        // TASK79_APPROVED_CUSTOMER_REFUND_NET_V1
        $approvedCustomerRefunds = \Illuminate\Support\Facades\Schema::hasTable('finance_booking_transactions')
            ? round(
                (float) \Illuminate\Support\Facades\DB::table('finance_booking_transactions')
                    ->where('booking_id', $booking->id)
                    ->where('entry_type', 'customer_refund')
                    ->where('status', 'approved')
                    ->sum('amount'),
                2
            )
            : 0.0;

        $paid = round(
            max(0, (float) $paid - $approvedCustomerRefunds),
            2
        );

        // MULTI_SERVICE_INVOICE_TOTAL_V1
        $invoiceHotels = Schema::hasTable('booking_hotels')
            ? DB::table('booking_hotels')
                ->where('booking_id', $booking->id)
                ->get(['hotel_total_amount'])
            : collect();

        $pricing = app(BookingServicePriceCalculator::class)
            ->analyze(
                $booking,
                $passengers,
                $invoiceHotels,
                $paymentRows->isNotEmpty()
                    || (float) ($booking->paid_amount ?? 0) > 0
            );
        $total = (float) $pricing['total'];
        $firstPayment = $paymentRows->first();
        $now = now();
        $payload = [
            'customer_name' => $booking->customer_name ?: 'Customer',
            'booking_no' => $booking->booking_no,
            'amount' => $total,
            'method' => $firstPayment?->method ?: ($booking->receipt_mode ?: ($existing?->method ?: 'Bank')),
            'status' => $paid > 0 && $total > 0 && $paid >= $total ? 'Paid' : 'Pending',
            'payment_date' => $this->dateValue($firstPayment?->payment_date ?? $booking->booking_date ?? $booking->created_at ?? null),
            'updated_at' => $now,
        ];

        $optional = [
            'customer_id' => $booking->customer_id ?? null,
            'booking_id' => $booking->id,
            'customer_phone' => $this->firstFilled(
                $booking->customer_phone ?? null,
                $booking->phone_no ?? null,
                $booking->mobile_no ?? null,
            ),
            'customer_email' => $booking->customer_email ?? null,
            'customer_address' => $booking->customer_address ?? null,
            'customer_city' => $booking->customer_city ?? null,
            'agent_name' => $booking->agent_name ?? null,
            'agent_id' => $this->agentIdByName((string) ($booking->agent_name ?? '')),
            'departure_airport' => $booking->departure_airport ?? null,
            'destination_airport' => $booking->destination_airport ?? null,
            'departure_date' => $this->dateValue($booking->departure_date ?? null),
            'return_date' => $this->dateValue($booking->return_date ?? null),
            'cabin_class' => $booking->cabin_class ?? null,
            'flight_type' => $booking->flight_type ?? null,
            'airline' => $booking->airline ?? null,
            'airline_confirmation' => $booking->airline_confirmation ?? $booking->pnr ?? null,
            'passenger_rows' => $passengers->isNotEmpty() ? $cipher->encrypt($passengers->toJson()) : null,
            'booking_fee' => $booking->booking_fee ?? 0,
            'amount_paid' => $paid,
            'due_date' => $this->dateValue($booking->due_date ?? $booking->departure_date ?? null),
        ];

        foreach ($optional as $column => $value) {
            if (Schema::hasColumn('payments', $column)) {
                $payload[$column] = $value;
            }
        }

        $payload = array_intersect_key($payload, array_flip(Schema::getColumnListing('payments')));

        if ($existing) {
            DB::table('payments')->where('id', $existing->id)->update($payload);

            return DB::table('payments')->where('id', $existing->id)->first();
        }

        $payload['invoice_no'] = $this->nextInvoiceNumber();
        $payload['created_at'] = $now;
        $payload = array_intersect_key($payload, array_flip(Schema::getColumnListing('payments')));
        $id = DB::table('payments')->insertGetId($payload);

        return DB::table('payments')->where('id', $id)->first();
    }

    private function firstFilled(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            $text = trim((string) ($value ?? ''));
            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }

    private function nextInvoiceNumber(): string
    {
        $prefix = 'INV-'.now('Asia/Karachi')->format('Y').'-';
        $start = strlen($prefix) + 1;
        $max = DB::table('payments')
            ->where('invoice_no', 'like', $prefix.'%')
            ->selectRaw("MAX(CAST(SUBSTRING(invoice_no, {$start}) AS UNSIGNED)) as max_number")
            ->value('max_number');
        $next = max(5000, (int) $max) + 1;

        do {
            $invoiceNo = $prefix.$next;
            $exists = DB::table('payments')->where('invoice_no', $invoiceNo)->exists();
            $next++;
        } while ($exists);

        return $invoiceNo;
    }

    private function bookingTotal(object $booking, $passengers): float
    {
        $candidates = [
            $booking->sale_price ?? null,
            $booking->total_amount ?? null,
        ];
        $services = collect(explode(',', strtolower((string) ($booking->services ?? ''))))
            ->map(fn (string $service): string => trim($service))
            ->filter();

        if ($services->contains('visa')) {
            $candidates[] = $booking->visa_total_amount ?? null;
        }
        if ($services->contains('hotel')) {
            $candidates[] = $booking->hotel_total_amount ?? null;
        }
        if ($services->contains('transportation') || $services->contains('transport')) {
            $candidates[] = $booking->transport_total_amount ?? null;
        }
        if ($passengers->isNotEmpty()) {
            $candidates[] = $passengers->sum(fn ($passenger): float => (float) ($passenger->total_amount ?? 0));
        }
        $candidates[] = $booking->passenger_total ?? null;

        foreach ($candidates as $candidate) {
            $amount = round((float) $candidate, 2);
            if ($amount > 0) {
                return $amount;
            }
        }

        return 0.0;
    }

    private function dateValue(mixed $value): string
    {
        if (blank($value)) {
            return now('Asia/Karachi')->toDateString();
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            return now('Asia/Karachi')->toDateString();
        }
    }

    private function agentIdByName(string $name): ?int
    {
        if ($name === '' || ! Schema::hasTable('users')) {
            return null;
        }

        return DB::table('users')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');
    }
}
