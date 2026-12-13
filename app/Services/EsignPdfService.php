<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use App\Models\EsignDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class EsignPdfService
{
    public function ensurePdf(string $documentType, ?int $bookingId = null, ?int $paymentId = null, ?int $receiptId = null): array
    {
        $booking = $bookingId ? DB::table('bookings')->where('id', $bookingId)->first() : null;
        $payment = $paymentId ? DB::table('payments')->where('id', $paymentId)->first() : null;
        $receipt = $receiptId ? DB::table('booking_receipts')->where('id', $receiptId)->first() : null;

        if (! $booking && $payment?->booking_id) {
            $booking = DB::table('bookings')->where('id', $payment->booking_id)->first();
        }

        if (! $booking && $receipt?->booking_id) {
            $booking = DB::table('bookings')->where('id', $receipt->booking_id)->first();
        }

        if (! $booking && ! $payment) {
            throw new RuntimeException('A booking or payment is required before creating an e-sign document.');
        }

        $customer = $booking?->customer_id
            ? DB::table('crm_customers')->where('id', $booking->customer_id)->first()
            : null;
        $passengers = $booking
            ? DB::table('booking_passengers')->where('booking_id', $booking->id)->orderBy('id')->get()
            : collect();
        // ESIGN_LEGACY_FLIGHT_ORIGIN_FILTER_V1B
        $esignFlightBooking =
            $this->esignFlightBooking(
                $booking
            );

        $logo = $this->logoDataUri();
        $html = view('esign.document', compact('documentType', 'booking', 'esignFlightBooking', 'payment', 'receipt', 'customer', 'passengers', 'logo'))->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4');
        $dompdf->render();

        $safeType = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $documentType) ?: 'document');
        $owner = $booking?->booking_no ?: ($payment?->invoice_no ?: 'esign');
        $path = 'esign/source/'.$safeType.'-'.preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $owner).'-'.now()->format('YmdHis').'.pdf';
        Storage::disk('local')->put($path, $dompdf->output());

        return ['path' => $path, 'booking' => $booking, 'payment' => $payment, 'receipt' => $receipt];
    }

    public function previewPdf(
        string $documentType,
        ?int $bookingId = null,
        ?int $paymentId = null,
        ?int $receiptId = null
    ): string {
        $booking = $bookingId
            ? DB::table('bookings')->where('id', $bookingId)->first()
            : null;

        $payment = $paymentId
            ? DB::table('payments')->where('id', $paymentId)->first()
            : null;

        $receipt = $receiptId
            ? DB::table('booking_receipts')->where('id', $receiptId)->first()
            : null;

        if (! $booking && $payment?->booking_id) {
            $booking = DB::table('bookings')
                ->where('id', $payment->booking_id)
                ->first();
        }

        if (! $booking && $receipt?->booking_id) {
            $booking = DB::table('bookings')
                ->where('id', $receipt->booking_id)
                ->first();
        }

        if (! $booking && ! $payment) {
            throw new RuntimeException(
                'A booking or payment is required before previewing an e-sign document.'
            );
        }

        $customer = $booking?->customer_id
            ? DB::table('crm_customers')
                ->where('id', $booking->customer_id)
                ->first()
            : null;

        $passengers = $booking
            ? DB::table('booking_passengers')
                ->where('booking_id', $booking->id)
                ->orderBy('id')
                ->get()
            : collect();

        // ESIGN_PREVIEW_LEGACY_FILTER_V3
        // Preview must use the same Legacy-origin filtering
        // as the generated source and signed E-Sign PDFs.
        $esignFlightBooking =
            $this->esignFlightBooking(
                $booking
            );

        $logo = $this->logoDataUri();

        $html = view(
            'esign.document',
            compact(
                'documentType',
                'booking',
                'esignFlightBooking',
                'payment',
                'receipt',
                'customer',
                'passengers',
                'logo'
            )
        )->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf->output();
    }

    public function createSignedPdf(EsignDocument $document, string $signatureDataUrl, string $signedName, string $ipAddress): string
    {
        $booking = $document->booking_id ? DB::table('bookings')->where('id', $document->booking_id)->first() : null;
        $payment = $document->payment_id ? DB::table('payments')->where('id', $document->payment_id)->first() : null;
        $receipt = $document->booking_receipt_id ? DB::table('booking_receipts')->where('id', $document->booking_receipt_id)->first() : null;
        $customer = $document->customer_id ? DB::table('crm_customers')->where('id', $document->customer_id)->first() : null;
        $passengers = $booking
            ? DB::table('booking_passengers')->where('booking_id', $booking->id)->orderBy('id')->get()
            : collect();
        $esignFlightBooking =
            $this->esignFlightBooking(
                $booking
            );

        $logo = $this->logoDataUri();
        $signature = $this->safeSignatureDataUri($signatureDataUrl);
        $documentType = $this->documentLabel((string) $document->document_type);
        $completedAt = now();
        $sourcePdfName = $document->source_pdf_path ? basename((string) $document->source_pdf_path) : null;
        $html = view('esign.signed', compact(
            'document',
            'documentType',
            'booking',
            'esignFlightBooking',
            'payment',
            'receipt',
            'customer',
            'passengers',
            'logo',
            'signature',
            'signedName',
            'ipAddress',
            'completedAt',
            'sourcePdfName',
        ))->render();

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4');
        $dompdf->render();

        $path = 'esign/signed/internal-'.$document->id.'-'.$completedAt->format('YmdHis').'.pdf';
        Storage::disk('local')->put($path, $dompdf->output());

        return $path;
    }

    // ESIGN_LEGACY_FLIGHT_ORIGIN_FILTER_V1B
    // Legacy -> RR duplicates may still contain old flight values.
    // For E-Sign only, an unchanged Legacy-origin flight value is
    // hidden. Values added or changed inside the CRM remain visible.
    private function esignFlightBooking(
        ?object $booking
    ): ?object {
        if (
            ! $booking
            || empty($booking->id)
            || ! Schema::hasTable(
                'legacy_panel_import_map'
            )
        ) {
            return $booking;
        }

        $map =
            DB::table(
                'legacy_panel_import_map'
            )
                ->where(
                    'entity',
                    'booking_duplicate'
                )
                ->where(
                    'local_id',
                    (int) $booking->id
                )
                ->first([
                    'legacy_id',
                ]);

        if (! $map) {
            return $booking;
        }

        $legacyNo =
            preg_replace(
                '/[^0-9]/',
                '',
                (string) $map->legacy_id
            );

        if ($legacyNo === '') {
            return $booking;
        }

        $legacy =
            DB::table('bookings')
                ->where(
                    'booking_no',
                    'LEGACY-'.$legacyNo
                )
                ->first();

        if (! $legacy) {
            return $booking;
        }

        $display =
            clone $booking;

        $fields = [
            'flight_supplier',
            'supplier_agent',
            'supplier_reference',
            'departure_airport',
            'destination_airport',

            // ESIGN_TRAVEL_LEGACY_ORIGIN_FILTER_V2
            'destination',

            // ESIGN_CURRENT_CRM_TRAVEL_DATES_V1
            // Travel dates on an active CRM booking remain authoritative
            // even when they match the original Legacy booking.
            'via',
            'flight_type',
            'cabin_class',
            'airline',
            'airline_confirmation',
            'pnr',
            'gds',
            'pnr_expiry',
            'fare_expiry',
            'pnr_details',
            'client_ticket_number',
        ];

        $normalize =
            static function (
                mixed $value
            ): ?string {
                if ($value === null) {
                    return null;
                }

                $value =
                    trim(
                        (string) $value
                    );

                if (
                    $value === ''
                    || $value === '-'
                ) {
                    return null;
                }

                $value =
                    preg_replace(
                        '/\s+/u',
                        ' ',
                        $value
                    )
                    ?? $value;

                return mb_strtolower(
                    trim($value)
                );
            };

        foreach ($fields as $field) {
            if (
                ! property_exists(
                    $display,
                    $field
                )
            ) {
                continue;
            }

            $current =
                $normalize(
                    $display->{$field}
                    ?? null
                );

            $legacyValue =
                $normalize(
                    $legacy->{$field}
                    ?? null
                );

            if (
                $current !== null
                && $legacyValue !== null
                && $current === $legacyValue
            ) {
                $display->{$field} =
                    null;
            }
        }

        return $display;
    }

    private function logoDataUri(): ?string
    {
        $path = public_path('images/rr-travels-logo.jpeg');

        return is_file($path) ? 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($path)) : null;
    }

    private function safeSignatureDataUri(string $signatureDataUrl): string
    {
        if (! preg_match('/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/', $signatureDataUrl)) {
            throw new RuntimeException('Signature image is invalid. Please clear and sign again.');
        }

        return $signatureDataUrl;
    }

    private function documentLabel(string $type): string
    {
        return [
            'booking_confirmation' => 'Booking Confirmation',
            'payment_receipt' => 'Payment Receipt',
            'invoice' => 'Invoice',
            'travel_agreement' => 'Travel Agreement / Terms & Conditions',
        ][$type] ?? ucfirst(str_replace('_', ' ', $type));
    }
}
