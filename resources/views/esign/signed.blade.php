<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>Signed {{ $documentType }} - RR Travels CRM</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #102033; font-size: 12px; line-height: 1.45; }
        .header { display: table; width: 100%; border-bottom: 2px solid #0f766e; padding-bottom: 12px; margin-bottom: 20px; }
        .brand, .meta { display: table-cell; vertical-align: top; }
        .brand img { width: 72px; display: inline-block; vertical-align: middle; margin-right: 10px; }
        h1 { margin: 0; font-size: 22px; color: #0f172a; }
        h2 { font-size: 15px; color: #0f766e; border-bottom: 1px solid #d8e2ea; padding-bottom: 5px; margin-top: 20px; }
        .meta { text-align: right; color: #526176; }
        .grid { width: 100%; border-collapse: collapse; margin-top: 8px; }
        .grid td, .grid th { border: 1px solid #d8e2ea; padding: 7px; vertical-align: top; }
        .grid th { background: #eef7f6; text-align: left; }
        .document-terms { margin-top: 22px; border: 1px solid #d8e2ea; padding: 12px; background: #f8fafc; page-break-inside: auto; }
        .document-terms h2 { margin-top: 0; }
        .terms-intro { margin: 6px 0; }
        .terms-notice { margin: 7px 0; color: #9f3412; font-weight: bold; text-align: center; }
        .document-terms ol { margin: 8px 0 0 18px; padding: 0; }
        .document-terms li { margin-bottom: 6px; font-size: 10px; line-height: 1.4; }
        .terms-complete { margin-top: 8px; font-size: 10px; }
        .terms-complete a, .terms-complete span { color: #0f766e; }
        .signature { margin-top: 28px; border: 2px solid #0f766e; padding: 16px; background: #f8fffd; }
        .signature img { max-width: 360px; max-height: 120px; display: block; margin: 8px 0; }
        .small { color: #64748b; font-size: 11px; }
        .seal { color: #0f766e; font-weight: bold; text-transform: uppercase; letter-spacing: .04em; }
    </style>
</head>
<body>
    <div class="header">
        <div class="brand">
            @if($logo)<img src="{{ $logo }}" alt="RR Travels">@endif
            <h1>Signed {{ $documentType }}</h1>
            <div class="small">RR Travels CRM built-in electronic signature certificate</div>
        </div>
        <div class="meta">
            <strong>Signed</strong><br>{{ $completedAt->format('d M Y H:i') }}<br>
            <strong>Booking</strong><br>{{ $booking->booking_no ?? '-' }}
        </div>
    </div>

    <p class="seal">Completed electronically through secure RR Travels CRM signing link</p>

    <h2>Customer</h2>
    <table class="grid">
        <tr><th>Name</th><td>{{ $signedName }}</td><th>Email</th><td>{{ $document->recipient_email }}</td></tr>
        <tr><th>Phone</th><td>{{ $customer->phone ?? $booking->customer_phone ?? $payment->customer_phone ?? '-' }}</td><th>IP Address</th><td>{{ $ipAddress }}</td></tr>
    </table>

    {{-- ESIGN_TRAVEL_LEGACY_ORIGIN_FILTER_V2 --}}
    @php
        $travelBooking =
            $esignFlightBooking
            ?? $booking;
    @endphp

    {{-- ESIGN_TRAVEL_DESTINATION_CRM_FALLBACK_V3 --}}
    <h2>Travel / Finance Details</h2>
    <table class="grid">
        <tr><th>Document</th><td>{{ $documentType }}</td><th>Original PDF</th><td>{{ $sourcePdfName ?? '-' }}</td></tr>
        <tr><th>Service</th><td>{{ $booking->services ?? $booking->package_title ?? 'Travel services' }}</td><th>Destination</th><td>{{ $travelBooking->destination ?? $travelBooking->destination_airport ?? '-' }}</td></tr>
        <tr><th>Departure</th><td>{{ $travelBooking->departure_date ?? $payment->departure_date ?? '-' }}</td><th>Return</th><td>{{ $travelBooking->return_date ?? $payment->return_date ?? '-' }}</td></tr>
        <tr><th>Invoice / Receipt</th><td>{{ $payment->invoice_no ?? $receipt->receipt_no ?? '-' }}</td><th>Total</th><td>GBP {{ number_format((float) ($booking->sale_price ?? $booking->total_amount ?? $payment->amount ?? $receipt->total_amount ?? 0), 2) }}</td></tr>
        <tr><th>Amount Paid</th><td colspan="3">GBP {{ number_format((float) ($booking->paid_amount ?? $receipt->paid_amount ?? $payment->amount_paid ?? $payment->amount ?? 0), 2) }}</td></tr>
    </table>

    @include('esign.partials.flight-details')

    @if($passengers->isNotEmpty())
        <h2>Passengers</h2>
        <table class="grid">
            <tr><th>Name</th><th>Type</th><th>DOB</th><th>Total</th></tr>
            @foreach($passengers as $passenger)
                @php
                    // ESIGN_PASSENGER_DECRYPTION_V1
                    //
                    // Passenger data remains encrypted in storage.
                    // It is decrypted only while generating the
                    // customer-facing electronic signature PDF.
                    $passenger = (object) app(
                        \App\Services\PersonalDataCipher::class
                    )->decryptRecursive(
                        (array) $passenger
                    );

                    $passengerName = trim(
                        implode(
                            ' ',
                            array_filter([
                                $passenger->title ?? '',
                                $passenger->first_name ?? '',
                                $passenger->middle_name ?? '',
                                $passenger->surname ?? '',
                            ])
                        )
                    );
                @endphp
                <tr>
                    <td>{{ $passengerName ?: '-' }}</td>
                    <td>{{ $passenger->passenger_type ?? '-' }}</td>
                    <td>{{ $passenger->dob ?? '-' }}</td>
                    <td>GBP {{ number_format((float) ($passenger->total_amount ?? 0), 2) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @include('documents.terms')

    <div class="signature">
        <h2>Electronic Signature</h2>
        <table class="grid">
            <tr><th>Signed by</th><td>{{ $signedName }}</td></tr>
            <tr><th>Signature</th><td><img src="{{ $signature }}" alt="Customer signature"></td></tr>
            <tr><th>Date</th><td>{{ $completedAt->format('d M Y H:i') }}</td></tr>
            <tr><th>Document ID</th><td>{{ $document->id }}</td></tr>
        </table>
    </div>
</body>
</html>
