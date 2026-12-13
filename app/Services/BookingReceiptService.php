<?php

namespace App\Services;

use App\Models\BookingReceipt;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class BookingReceiptService
{
    public function __construct(private readonly PersonalDataCipher $cipher)
    {
    }

    public function generate(int $bookingId): BookingReceipt
    {
        $booking = DB::table('bookings')->where('id', $bookingId)->first();

        if (! $booking) {
            throw new RuntimeException('Booking not found for receipt generation.');
        }

        $booking = (object) $this->cipher->decryptRecursive((array) $booking);
        $receipt = $this->receiptFor($booking);

        try {
            $payments = DB::table('booking_payment_rows')
                ->where('booking_id', $bookingId)
                ->orderBy('payment_date')
                ->orderBy('id')
                ->get();
            $passengers = DB::table('booking_passengers')
                ->where('booking_id', $bookingId)
                ->orderBy('id')
                ->get()
                ->map(fn (object $passenger): object => (object) $this->cipher->decryptRecursive((array) $passenger));
            $customer = $booking->customer_id
                ? DB::table('crm_customers')->where('id', $booking->customer_id)->first()
                : null;
            if ($customer) {
                $customer = (object) $this->cipher->decryptRecursive((array) $customer);
            }
            $customer = $this->receiptCustomer($booking, $customer);

            // CUSTOM_SERVICES_RECEIPT_HOTELS_V1
            $additionalHotels = Schema::hasTable('booking_hotels')
                ? DB::table('booking_hotels')
                    ->where('booking_id', $bookingId)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get([
                        'hotel_name',
                        'hotel_country',
                        'hotel_city',
                        'hotel_check_in_date',
                        'hotel_check_out_date',
                        'hotel_nights',
                        'hotel_rooms',
                        'hotel_room_type',
                        'hotel_meal_plan',
                        'hotel_confirmation_no',
                        'hotel_voucher_no',
                        'hotel_total_amount',
                    ])
                : collect();

            // MULTI_SERVICE_FINANCIAL_TOTAL_V1
            $pricing = app(BookingServicePriceCalculator::class)
                ->analyze(
                    $booking,
                    $passengers,
                    $additionalHotels,
                    $payments->isNotEmpty()
                        || (float) ($booking->paid_amount ?? 0) > 0
                );
            $total = (float) $pricing['total'];
            $paid = $payments->isNotEmpty()
                ? $this->money($payments->sum(fn ($payment) => (float) $payment->amount))
                : $this->money($booking->paid_amount ?? 0);
            $approvedCustomerRefunds = \Illuminate\Support\Facades\Schema::hasTable('finance_booking_transactions')
                ? round(
                    (float) \Illuminate\Support\Facades\DB::table('finance_booking_transactions')
                        ->where('booking_id', $bookingId)
                        ->where('entry_type', 'customer_refund')
                        ->where('status', 'approved')
                        ->sum('amount'),
                    2
                )
                : 0.0;

            $grossCustomerPaid = $payments->isNotEmpty()
                ? round((float) $payments->sum(
                    fn ($payment) => (float) $payment->amount
                ), 2)
                : round((float) ($booking->paid_amount ?? 0), 2);

            $paid = $this->money(
                max(0, $grossCustomerPaid - $approvedCustomerRefunds)
            );

            $balance = $this->money(max(0, $total - $paid));
            $logo = $this->logoDataUri();
            $html = view('receipts.booking', compact('booking', 'customer', 'payments', 'passengers', 'receipt', 'total', 'paid', 'balance', 'logo', 'additionalHotels', 'pricing'))->render();

            $options = new Options;
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');
            $dompdf = new Dompdf($options);
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4');
            $dompdf->render();

            $path = 'booking-receipts/'.$receipt->receipt_no.'.pdf';
            Storage::disk('local')->put($path, $dompdf->output());

            $receipt->update([
                'customer_id' => $booking->customer_id,

                // FINANCE_BALANCE_RECEIPT_STATUS_V1
                // Mark the receipt completed once no balance remains.
                'status' =>
                    $total > 0
                    && $balance <= 0.009
                        ? 'completed'
                        : 'pending',

                'pdf_path' => $path,
                'total_amount' => $total,
                'paid_amount' => $paid,
                'balance_amount' => $balance,
                'generation_error' => null,
                'generated_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            $receipt->update([
                'generation_error' => mb_substr($exception->getMessage(), 0, 2000),
                'generated_at' => null,
            ]);

            throw $exception;
        }

        return $receipt->fresh();
    }

    private function receiptFor(object $booking): BookingReceipt
    {
        $existing = BookingReceipt::where('booking_id', $booking->id)->first();

        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($booking): BookingReceipt {
            $latest = BookingReceipt::lockForUpdate()->orderByDesc('id')->first();
            $number = max(1000, (int) str_replace('REC-', '', (string) $latest?->receipt_no)) + 1;

            return BookingReceipt::create([
                'booking_id' => $booking->id,
                'customer_id' => $booking->customer_id,
                'receipt_no' => 'REC-'.$number,
                'status' => 'pending',
            ]);
        });
    }

    private function receiptCustomer(object $booking, ?object $customer): object
    {
        $data = $customer ? (array) $customer : [];
        $data['name'] = $this->firstFilled(
            $booking->customer_name ?? null,
            $customer?->name ?? null,
        );
        $data['phone'] = $this->firstFilled(
            $booking->customer_phone ?? null,
            $booking->phone_no ?? null,
            $booking->mobile_no ?? null,
            $customer?->phone ?? null,
        );
        $data['email'] = $this->firstFilled(
            $booking->customer_email ?? null,
            $customer?->email ?? null,
        );

        return (object) $data;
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

    private function logoDataUri(): ?string
    {
        $path = public_path('images/rr-travels-logo.jpeg');

        if (! is_file($path)) {
            return null;
        }

        return 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($path));
    }

    private function money(float|int|string|null $amount): float
    {
        return round((float) $amount, 2);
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
            $amount = $this->money($candidate);
            if ($amount > 0) {
                return $amount;
            }
        }

        return 0.0;
    }
}
