<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BookingAudit extends Command
{
    protected $signature = 'bookings:audit {--booking-no=} {--id=}';

    protected $description = 'Audit a booking, passengers, payments, totals, and service-specific receipt data.';

    public function handle(): int
    {
        $bookingNo = $this->option('booking-no');
        $id = $this->option('id');

        $query = DB::table('bookings');
        if ($id) {
            $query->where('id', (int) $id);
        } elseif ($bookingNo) {
            $query->where('booking_no', (string) $bookingNo);
        } else {
            $this->error('Provide --booking-no=RR-1001 or --id=1.');

            return self::FAILURE;
        }

        $booking = $query->first();
        if (! $booking) {
            $this->error('Booking not found.');

            return self::FAILURE;
        }

        $bookingData = (array) $booking;
        $passengers = Schema::hasTable('booking_passengers')
            ? DB::table('booking_passengers')->where('booking_id', $booking->id)->orderBy('id')->get()
            : collect();
        $paymentRows = Schema::hasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')->where('booking_id', $booking->id)->orderBy('payment_date')->orderBy('id')->get()
            : collect();
        $payments = Schema::hasTable('payments')
            ? DB::table('payments')->where('booking_id', $booking->id)->orWhere('booking_no', $booking->booking_no)->orderBy('id')->get()
            : collect();

        $serviceTotal = $this->serviceTotal($bookingData);
        $passengerTotal = round($passengers->sum(fn ($row): float => (float) ($row->total_amount ?? 0)), 2);
        $bookingTotal = $this->firstPositive([
            $booking->sale_price ?? null,
            $booking->total_amount ?? null,
            $serviceTotal,
            $passengerTotal,
            $booking->paid_amount ?? null,
        ]);
        $paidTotal = round($paymentRows->sum(fn ($row): float => (float) ($row->amount ?? 0)), 2);
        if ($paidTotal <= 0) {
            $paidTotal = round($payments->sum(fn ($row): float => (float) ($row->amount ?? $row->amount_paid ?? 0)), 2);
        }
        if ($paidTotal <= 0) {
            $paidTotal = round((float) ($booking->paid_amount ?? 0), 2);
        }

        $visaFields = collect($bookingData)->filter(fn ($value, $key): bool => str_starts_with((string) $key, 'visa_') && filled($value));
        $hotelFields = collect($bookingData)->filter(fn ($value, $key): bool => str_starts_with((string) $key, 'hotel_') && filled($value));
        $transportFields = collect($bookingData)->filter(fn ($value, $key): bool => str_starts_with((string) $key, 'transport_') && filled($value));
        $services = $this->selectedServices((string) ($booking->services ?? ''));
        $hasFlight = in_array('flight', $services, true);
        $hasVisa = in_array('visa', $services, true);
        $hasHotel = in_array('hotel', $services, true);
        $hasTransport = in_array('transportation', $services, true) || in_array('transport', $services, true);

        $this->line('booking id: '.$booking->id);
        $this->line('booking_no: '.$booking->booking_no);
        $this->line('selected services: '.($booking->services ?: '-'));
        $this->line('frontend service payload: persisted bookings.services = '.($booking->services ?: '-'));
        $this->line('backend detected services: '.($services === [] ? '-' : implode(', ', $services)));
        $this->line('flight validation required: '.($hasFlight ? 'yes' : 'no'));
        $this->line('visa validation required: '.($hasVisa ? 'yes' : 'no'));
        $this->line('hotel validation required: '.($hasHotel ? 'yes' : 'no'));
        $this->line('transport validation required: '.($hasTransport ? 'yes' : 'no'));
        $this->line('which validation groups ran: '.implode(', ', array_filter([
            $hasFlight ? 'Flight' : null,
            $hasVisa ? 'Visa' : null,
            $hasHotel ? 'Hotel' : null,
            $hasTransport ? 'Transportation' : null,
        ])));
        $this->line('visa fields saved: '.($visaFields->isNotEmpty() ? 'yes' : 'no'));
        $this->line('hotel fields saved: '.($hotelFields->isNotEmpty() ? 'yes' : 'no'));
        $this->line('transport fields saved: '.($transportFields->isNotEmpty() ? 'yes' : 'no'));
        $this->line('passenger rows count: '.$passengers->count());
        $this->table(['id', 'title', 'first_name', 'surname', 'type', 'flight', 'hotel', 'cab', 'fee', 'total'], $passengers->map(fn ($row): array => [
            $row->id,
            $row->title,
            $row->first_name,
            $row->surname,
            $row->passenger_type,
            $row->flight_amount,
            $row->hotel_amount,
            $row->cab_amount,
            $row->fee_amount,
            $row->total_amount,
        ])->all());
        $this->line('payment rows count: '.$paymentRows->count());
        $this->table(['id', 'method', 'date', 'amount', 'reference'], $paymentRows->map(fn ($row): array => [
            $row->id,
            $row->method,
            $row->payment_date,
            $row->amount,
            $row->payment_reference ?: $row->reference_note,
        ])->all());
        $this->line('booking total: '.number_format($bookingTotal, 2, '.', ''));
        $this->line('paid total: '.number_format($paidTotal, 2, '.', ''));
        $this->line('balance: '.number_format(max(0, $bookingTotal - $paidTotal), 2, '.', ''));
        $this->line('receipt total source: '.$this->totalSource($bookingData, $serviceTotal, $passengerTotal));
        $this->line('edit form payload source: bookings API enrichBookingRecord + booking_passengers/payment_rows');

        return self::SUCCESS;
    }

    private function serviceTotal(array $booking): float
    {
        $services = collect($this->selectedServices((string) ($booking['services'] ?? '')));
        $values = [];
        if ($services->contains('visa')) {
            $values[] = $booking['visa_total_amount'] ?? null;
        }
        if ($services->contains('hotel')) {
            $values[] = $booking['hotel_total_amount'] ?? null;
        }
        if ($services->contains('transportation') || $services->contains('transport')) {
            $values[] = $booking['transport_total_amount'] ?? null;
        }

        return $this->firstPositive($values);
    }

    private function selectedServices(string $services): array
    {
        return collect(explode(',', strtolower($services)))
            ->map(fn (string $service): string => trim($service))
            ->filter()
            ->values()
            ->all();
    }

    private function firstPositive(array $values): float
    {
        foreach ($values as $value) {
            $amount = round((float) ($value ?? 0), 2);
            if ($amount > 0) {
                return $amount;
            }
        }

        return 0.0;
    }

    private function totalSource(array $booking, float $serviceTotal, float $passengerTotal): string
    {
        foreach (['sale_price', 'total_amount'] as $field) {
            if ((float) ($booking[$field] ?? 0) > 0) {
                return $field;
            }
        }
        if ($serviceTotal > 0) {
            return 'selected service total';
        }
        if ($passengerTotal > 0) {
            return 'booking_passengers total';
        }

        return 'paid_amount/zero fallback';
    }
}
