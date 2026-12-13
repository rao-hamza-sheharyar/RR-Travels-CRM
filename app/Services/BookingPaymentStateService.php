<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

// UNIVERSAL_BOOKING_PAYMENT_STATE_V1
class BookingPaymentStateService
{
    public function syncTotals(
        int $bookingId
    ): array {
        $booking = DB::table('bookings')
            ->where('id', $bookingId)
            ->first();

        if (! $booking) {
            throw new RuntimeException(
                'Booking was not found for payment synchronization.'
            );
        }

        $rows = Schema::hasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')
                ->where('booking_id', $bookingId)
                ->get([
                    'method',
                    'amount',
                ])
            : collect();

        $totalPaid = round(
            (float) $rows->sum(
                fn (object $row): float =>
                    (float) $row->amount
            ),
            2
        );

        $methods = $rows
            ->pluck('method')
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        $updates = [
            'updated_at' => now(),
        ];

        if (
            Schema::hasColumn(
                'bookings',
                'paid_amount'
            )
        ) {
            $updates['paid_amount'] =
                number_format(
                    $totalPaid,
                    2,
                    '.',
                    ''
                );
        }

        if (
            Schema::hasColumn(
                'bookings',
                'receipt_mode'
            )
        ) {
            $updates['receipt_mode'] =
                $methods !== ''
                    ? $methods
                    : null;
        }

        DB::table('bookings')
            ->where('id', $bookingId)
            ->update($updates);

        return [
            'booking_id' =>
                $bookingId,

            'payment_rows' =>
                $rows->count(),

            'total_paid' =>
                $totalPaid,

            'methods' =>
                $methods,
        ];
    }
}
