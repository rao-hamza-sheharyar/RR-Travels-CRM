<?php

namespace App\Console\Commands;

use App\Services\BookingDocumentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateMissingBookingDocuments extends Command
{
    protected $signature = 'bookings:generate-missing-documents {--booking-no= : Booking number, for example RR-1008}';

    protected $description = 'Create or repair missing booking receipt and invoice records for a booking.';

    public function handle(BookingDocumentService $documents): int
    {
        $bookingNo = trim((string) $this->option('booking-no'));

        if ($bookingNo === '') {
            $this->error('Please provide --booking-no=RR-XXXX.');
            return self::FAILURE;
        }

        $booking = DB::table('bookings')->where('booking_no', $bookingNo)->first();

        if (! $booking) {
            $this->error("Booking {$bookingNo} was not found.");
            return self::FAILURE;
        }

        $result = $documents->ensureForBooking((int) $booking->id);

        $this->table(['Check', 'Value'], [
            ['booking id', $result['booking_id']],
            ['booking no', $result['booking_no']],
            ['passenger rows', $result['passenger_rows']],
            ['payment rows', $result['payment_rows']],
            ['pending receipt exists', $this->yesNo($result['pending_receipt_exists'])],
            ['pending receipt id', $result['pending_receipt_id']],
            ['receipt no', $result['receipt_no']],
            ['receipt pdf path exists', $this->yesNo($result['receipt_pdf_exists'])],
            ['receipt pdf path', $result['receipt_pdf_path'] ?: 'none'],
            ['invoice exists', $this->yesNo($result['invoice_exists'])],
            ['invoice payment id', $result['invoice_payment_id'] ?: 'none'],
            ['invoice no', $result['invoice_no'] ?: 'none'],
            ['invoice pdf route exists', $this->yesNo($result['invoice_pdf_route_exists'])],
            ['fixed', $this->yesNo($result['fixed'])],
        ]);

        $this->info($result['fixed'] ? 'Booking documents repaired.' : 'Booking documents already looked complete.');

        return self::SUCCESS;
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }
}
