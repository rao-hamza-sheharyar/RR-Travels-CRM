<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $receipt->receipt_no }} - Booking Receipt</title>
    <style>
        @page { margin: 28px 34px; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #202b38; font-family: DejaVu Sans, sans-serif; font-size: 11px; }
        .header { border-bottom: 3px solid #16877f; padding-bottom: 16px; }
        .brand { display: table; width: 100%; }
        .brand > div { display: table-cell; vertical-align: middle; }
        .logo { width: 90px; max-height: 58px; object-fit: contain; }
        .brand-copy { text-align: right; }
        .brand-copy h1 { margin: 0; font-size: 25px; color: #172434; }
        .brand-copy p { margin: 4px 0 0; color: #657287; }
        .document-title { margin: 20px 0 14px; color: #16877f; font-size: 24px; }
        .grid { display: table; width: 100%; table-layout: fixed; margin-bottom: 14px; }
        .grid > section { display: table-cell; width: 50%; padding-right: 14px; vertical-align: top; }
        .grid > section:last-child { padding-right: 0; padding-left: 14px; }
        .box { border: 1px solid #dfe5eb; border-radius: 5px; padding: 12px; }
        h2 { margin: 0 0 8px; font-size: 13px; color: #172434; }
        .line { margin: 4px 0; }
        .line strong { display: inline-block; width: 132px; color: #566477; }
        table { border-collapse: collapse; width: 100%; margin-top: 8px; }
        th { padding: 7px; background: #202b38; color: white; text-align: left; font-size: 10px; }
        td { border-bottom: 1px solid #e2e7ec; padding: 7px; vertical-align: top; }
        .money { text-align: right; white-space: nowrap; }
        .summary { margin-left: auto; width: 48%; margin-top: 16px; }
        .summary td:first-child { font-weight: bold; }
        .balance td { color: #b5472e; font-weight: bold; }
        .notes { margin-top: 16px; padding: 10px; background: #f5f8fa; border-left: 3px solid #16877f; }
        .document-terms { clear: both; margin-top: 24px; page-break-inside: auto; }
        .document-terms h2 { color: #16877f; border-bottom: 1px solid #dfe5eb; padding-bottom: 5px; }
        .terms-intro { margin: 7px 0; }
        .terms-notice { margin: 7px 0; font-weight: bold; text-align: center; color: #9f3412; }
        .document-terms ol { margin: 8px 0 0 18px; padding: 0; }
        .document-terms li { margin-bottom: 6px; font-size: 9.5px; line-height: 1.42; }
        .terms-complete { margin-top: 8px; font-size: 9.5px; }
        .terms-complete a, .terms-complete span { color: #16877f; }
        .passenger-summary { margin: 7px 0 4px; color: #566477; font-size: 10.5px; }
        .passenger-summary strong { color: #172434; }
        .footer { margin-top: 28px; border-top: 1px solid #dfe5eb; padding-top: 10px; text-align: center; color: #657287; font-size: 9px; }
    </style>
</head>
<body>
@php
    $services = collect(explode(',', strtolower((string) ($booking->services ?? ''))))
        ->map(fn ($service) => trim($service))
        ->filter();
    $hasFlight = $services->contains('flight');
    $hasVisa = $services->contains('visa');
    $hasHotel = $services->contains('hotel');
    $hasTransport = $services->contains('transportation') || $services->contains('transport');
    $displayValue = fn ($value) => filled($value ?? null) ? $value : '-';
    $displayMoney = fn ($value) => 'GBP '.number_format((float) ($value ?? 0), 2);
    $cleanPassengerTitle = function ($value) {
        $value = trim((string) $value);
        return strcasecmp($value, 'Title') === 0 ? '' : $value;
    };
    $normalizePassengerType = function ($value) {
        $type = strtolower(trim((string) ($value ?: 'Adult')));

        return match ($type) {
            'child', 'children' => 'Child',
            'infant', 'infrant', 'infants' => 'Infant',
            'youth', 'youths' => 'Youth',
            default => 'Adult',
        };
    };
    $pluralPassengerType = function ($type, $count) {
        $type = $type ?: 'Adult';

        if ((int) $count === 1) {
            return $type;
        }

        return match ($type) {
            'Child' => 'Children',
            'Infant' => 'Infants',
            'Youth' => 'Youths',
            default => 'Adults',
        };
    };
    $passengerQuantity = function ($passenger) {
        foreach (['quantity', 'qty', 'count', 'passenger_count'] as $key) {
            if (isset($passenger[$key]) && (int) $passenger[$key] > 0) {
                return (int) $passenger[$key];
            }
        }

        return 1;
    };
    $passengerRows = isset($passengers) && $passengers->isNotEmpty()
        ? $passengers->map(fn ($passenger) => (array) $passenger)->all()
        : json_decode((string) ($booking->passenger_rows ?? ''), true);
    if (! is_array($passengerRows) || $passengerRows === []) {
        $legacyTitle = $cleanPassengerTitle($booking->passenger_title ?? '');
        $passengerRows = [[
            'title' => $legacyTitle,
            'first_name' => $booking->passenger_first_name ?? '',
            'middle_name' => $booking->passenger_middle_name ?? '',
            'surname' => $booking->passenger_surname ?? '',
            'passenger_type' => $booking->passenger_type ?? 'Adult',
            'total_amount' => $booking->passenger_total ?? $total,
        ]];
    }
    $passengerTypeCounts = [];
    foreach ($passengerRows as $passenger) {
        $type = $normalizePassengerType($passenger['type'] ?? $passenger['passenger_type'] ?? 'Adult');
        $quantity = $passengerQuantity($passenger);
        $passengerTypeCounts[$type] = ($passengerTypeCounts[$type] ?? 0) + $quantity;
    }
    $passengerSummary = collect($passengerTypeCounts)
        ->map(fn ($count, $type) => $count.' '.$pluralPassengerType($type, $count))
        ->values()
        ->implode(', ');
@endphp
<header class="header">
    <div class="brand">
        <div>@if($logo)<img class="logo" src="{{ $logo }}" alt="RR Travels">@endif</div>
        <div class="brand-copy">
            <h1>RR Travels</h1>
            <p>Sales, Operations & Travel Management</p>
            <p>020 7078 8885 | info@rrtravels.co.uk</p>
        </div>
    </div>
</header>

<h1 class="document-title">Booking Receipt</h1>

<div class="grid">
    <section class="box">
        <h2>Receipt Details</h2>
        <div class="line"><strong>Receipt No</strong> {{ $receipt->receipt_no }}</div>
        <div class="line"><strong>Booking No</strong> {{ $booking->booking_no }}</div>
        <div class="line"><strong>Booking Date</strong> {{ $booking->booking_date ?? $booking->created_at }}</div>
        {{-- FINANCE_BALANCE_RECEIPT_DISPLAY_V1 --}}
        <div class="line"><strong>Status</strong> {{ $balance <= 0.009 ? 'Completed' : 'Pending' }}</div>
        <div class="line"><strong>Booking Agent</strong> {{ $booking->agent_name ?? '-' }}</div>
        <div class="line"><strong>Brand</strong> {{ $booking->booking_brand ?? 'RR Travels' }}</div>
    </section>
    <section class="box">
        <h2>Customer Details</h2>
        <div class="line"><strong>Name</strong> {{ $customer->name ?? $booking->customer_name }}</div>
        <div class="line"><strong>Phone</strong> {{ $customer->phone ?? $booking->customer_phone ?? $booking->phone_no ?? '-' }}</div>
        <div class="line"><strong>Email</strong> {{ $customer->email ?? $booking->customer_email ?? '-' }}</div>
        <div class="line"><strong>Address</strong> {{ $booking->customer_address ?? '-' }}</div>
        <div class="line"><strong>City / Postcode</strong> {{ trim(($booking->customer_city ?? '').' '.($booking->postal_code ?? '')) ?: '-' }}</div>
    </section>
</div>

<section class="box">
    <h2>Booking Summary</h2>
    <div class="grid" style="margin-bottom: 0">
        <section>
            <div class="line"><strong>Services</strong> {{ $booking->services ?? '-' }}</div>
            <div class="line"><strong>Package / Service</strong> {{ $booking->package_title ?? '-' }}</div>
            <div class="line"><strong>Destination</strong> {{ $booking->destination ?? '-' }}</div>
        </section>
        <section>
            <div class="line"><strong>Status</strong> {{ $booking->status ?? '-' }}</div>
            <div class="line"><strong>Applicants / Pax</strong> {{ $booking->visa_applicants ?? $booking->pax ?? count($passengerRows) }}</div>
            <div class="line"><strong>Documents Note</strong> {{ $booking->service_documents_note ?? '-' }}</div>
        </section>
    </div>
</section>

@if($hasFlight)
<section class="box" style="margin-top: 14px">
    <h2>Booking & Flight Details</h2>
    <div class="grid" style="margin-bottom: 0">
        <section>
            {{-- CUSTOMER_DOCUMENT_HIDE_FLIGHT_SUPPLIER_GDS_V1 --}}
            <div class="line"><strong>Airline</strong> {{ $displayValue($booking->airline ?? null) }}</div>
            <div class="line"><strong>PNR</strong> {{ $displayValue($booking->pnr ?? null) }}</div>
            <div class="line"><strong>Airline Confirmation</strong> {{ $displayValue($booking->airline_confirmation ?? null) }}</div>
        </section>
        <section>
            <div class="line"><strong>Route</strong> {{ $displayValue($booking->departure_airport ?? null) }} to {{ $displayValue($booking->destination_airport ?? null) }}</div>
            <div class="line"><strong>Via</strong> {{ $displayValue($booking->via ?? null) }}</div>
            <div class="line"><strong>Travel Dates</strong> {{ $displayValue($booking->departure_date ?? null) }}@if(! empty($booking->return_date)) to {{ $booking->return_date }}@endif</div>
            <div class="line"><strong>Flight Type</strong> {{ $displayValue($booking->flight_type ?? null) }}</div>
            <div class="line"><strong>Cabin Class</strong> {{ $displayValue($booking->cabin_class ?? null) }}</div>
        </section>
    </div>

{{-- JOHN_PNR_RECEIPT_PDF_V1 --}}
@if(filled($booking->pnr_details ?? null))
    <div style="margin-top:12px;padding:10px;border:1px solid #dfe5eb;border-left:3px solid #16877f;background:#f5f8fa;">
        <strong style="display:block;margin-bottom:7px;color:#172434;">PNR / Itinerary Details</strong>
        <div style="white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;font-family:DejaVu Sans Mono,monospace;font-size:9.5px;line-height:1.45;">{{ $booking->pnr_details }}</div>
    </div>
@endif
</section>
@endif

@if($hasVisa)
<section class="box" style="margin-top: 14px">
    <h2>Booking & Visa Details</h2>
    <div class="grid" style="margin-bottom: 0">
        <section>
            <div class="line"><strong>Country</strong> {{ $displayValue($booking->visa_destination_country ?? null) }}</div>
            <div class="line"><strong>Visa Type</strong> {{ $displayValue($booking->visa_type ?? null) }}</div>
            <div class="line"><strong>Purpose</strong> {{ $displayValue($booking->visa_purpose ?? null) }}</div>
            <div class="line"><strong>Entry Type</strong> {{ $displayValue($booking->visa_entry_type ?? null) }}</div>
            <div class="line"><strong>Validity</strong> {{ $displayValue($booking->visa_validity ?? null) }}</div>
            <div class="line"><strong>Processing</strong> {{ $displayValue($booking->visa_processing_type ?? null) }}</div>
        </section>
        <section>
            <div class="line"><strong>Travel Date</strong> {{ $displayValue($booking->visa_expected_travel_date ?? null) }}</div>
            <div class="line"><strong>Appointment</strong> {{ $displayValue($booking->visa_appointment_date ?? null) }}</div>
            <div class="line"><strong>Submission</strong> {{ $displayValue($booking->visa_submission_date ?? null) }}</div>
            <div class="line"><strong>Supplier</strong> {{ $displayValue($booking->visa_supplier ?? null) }}</div>
            <div class="line"><strong>Supplier Agent</strong> {{ $displayValue($booking->visa_supplier_agent ?? null) }}</div>
            <div class="line"><strong>Reference</strong> {{ $displayValue($booking->visa_supplier_reference ?? null) }}</div>
            <div class="line"><strong>Visa Total</strong> {{ $displayMoney($booking->visa_total_amount ?? 0) }}</div>
        </section>
    </div>
</section>
@endif

@if($hasHotel)
<section class="box" style="margin-top: 14px">
    <h2>Hotel Details</h2>
    <div class="grid" style="margin-bottom: 0">
        <section>
            <div class="line"><strong>Hotel</strong> {{ $displayValue($booking->hotel_name ?? null) }}</div>
            <div class="line"><strong>Location</strong> {{ trim(($booking->hotel_city ?? '').', '.($booking->hotel_country ?? ''), ' ,') ?: '-' }}</div>
            <div class="line"><strong>Check In</strong> {{ $displayValue($booking->hotel_check_in_date ?? null) }}</div>
            <div class="line"><strong>Check Out</strong> {{ $displayValue($booking->hotel_check_out_date ?? null) }}</div>
        </section>
        <section>
            <div class="line"><strong>Nights / Rooms</strong> {{ $booking->hotel_nights ?? '-' }} / {{ $booking->hotel_rooms ?? '-' }}</div>
            <div class="line"><strong>Room Type</strong> {{ $displayValue($booking->hotel_room_type ?? null) }}</div>
            <div class="line"><strong>Meal Plan</strong> {{ $displayValue($booking->hotel_meal_plan ?? null) }}</div>
            <div class="line"><strong>Hotel Total</strong> {{ $displayMoney($booking->hotel_total_amount ?? 0) }}</div>
        </section>
    </div>
</section>
@endif

@if($hasHotel && $additionalHotels->isNotEmpty())
@foreach($additionalHotels as $additionalHotel)
<section class="box" style="margin-top: 14px">
    <h2>Hotel {{ $loop->iteration + 1 }} Details</h2>
    <div class="grid" style="margin-bottom: 0">
        <section>
            <div class="line"><strong>Hotel</strong> {{ $displayValue($additionalHotel->hotel_name ?? null) }}</div>
            <div class="line"><strong>Location</strong> {{ trim(($additionalHotel->hotel_city ?? '').', '.($additionalHotel->hotel_country ?? ''), ' ,') ?: '-' }}</div>
            <div class="line"><strong>Check In</strong> {{ $displayValue($additionalHotel->hotel_check_in_date ?? null) }}</div>
            <div class="line"><strong>Check Out</strong> {{ $displayValue($additionalHotel->hotel_check_out_date ?? null) }}</div>
        </section>
        <section>
            <div class="line"><strong>Rooms</strong> {{ $displayValue($additionalHotel->hotel_rooms ?? null) }}</div>
            <div class="line"><strong>Room Type</strong> {{ $displayValue($additionalHotel->hotel_room_type ?? null) }}</div>
            <div class="line"><strong>Confirmation</strong> {{ $displayValue($additionalHotel->hotel_confirmation_no ?? null) }}</div>
            <div class="line"><strong>Hotel Total</strong> {{ $displayMoney($additionalHotel->hotel_total_amount ?? 0) }}</div>
        </section>
    </div>
</section>
@endforeach
@endif

@if($hasTransport)
<section class="box" style="margin-top: 14px">
    <h2>Transportation Details</h2>
    <div class="grid" style="margin-bottom: 0">
        <section>
            <div class="line"><strong>Pickup</strong> {{ $displayValue($booking->transport_pickup_location ?? null) }}</div>
            <div class="line"><strong>Drop-off</strong> {{ $displayValue($booking->transport_dropoff_location ?? null) }}</div>
            <div class="line"><strong>Pickup Date</strong> {{ $displayValue($booking->transport_pickup_date ?? null) }}</div>
            <div class="line"><strong>Pickup Time</strong> {{ $displayValue($booking->transport_pickup_time ?? null) }}</div>
        </section>
        <section>
            <div class="line"><strong>Vehicle</strong> {{ $displayValue($booking->transport_vehicle_type ?? null) }}</div>
            <div class="line"><strong>Passengers</strong> {{ $displayValue($booking->transport_passenger_count ?? null) }}</div>
            <div class="line"><strong>Supplier</strong> {{ $displayValue($booking->transport_supplier ?? null) }}</div>
            <div class="line"><strong>Transport Total</strong> {{ $displayMoney($booking->transport_total_amount ?? 0) }}</div>
        </section>
    </div>
</section>
@endif

<section style="margin-top: 14px">
    <h2>Passenger Details</h2>
    @if($passengerSummary)
        <div class="passenger-summary"><strong>Passenger Summary:</strong> {{ $passengerSummary }}</div>
    @endif
    <table>
        <thead><tr><th>#</th><th>Passenger</th><th>Type</th><th class="money">Total</th></tr></thead>
        <tbody>
        @foreach($passengerRows as $index => $passenger)
            @php
                $rowTitle = $cleanPassengerTitle($passenger['title'] ?? $passenger['passenger_title'] ?? '');
                $name = trim(implode(' ', array_filter([
                    $rowTitle,
                    $passenger['first_name'] ?? $passenger['passenger_first_name'] ?? '',
                    $passenger['middle_name'] ?? $passenger['passenger_middle_name'] ?? '',
                    $passenger['surname'] ?? $passenger['passenger_surname'] ?? '',
                ])));
                $rowType = $normalizePassengerType($passenger['type'] ?? $passenger['passenger_type'] ?? 'Adult');
                $rowQuantity = $passengerQuantity($passenger);
                $rowTypeLabel = $rowQuantity.' '.$pluralPassengerType($rowType, $rowQuantity);
                $rowTotal = (float) ($passenger['total'] ?? $passenger['total_amount'] ?? $passenger['passenger_total'] ?? 0);
                if ($rowTotal <= 0 && count($passengerRows) === 1) {
                    $rowTotal = (float) $total;
                }
            @endphp
            <tr>
                <td>{{ $index + 1 }}</td>
                <td>{{ $name ?: $booking->customer_name }}</td>
                <td>{{ $rowTypeLabel }}</td>
                <td class="money">GBP {{ number_format($rowTotal, 2) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>

@if(!empty($pricing['additions']))
<section class="box" style="margin-top: 14px">
    <h2>Service Charges Breakdown</h2>
    <table>
        <thead>
            <tr>
                <th>Service</th>
                <th class="money">Amount</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Existing Booking / Passenger Charges</td>
                <td class="money">GBP {{ number_format((float) $pricing['base'], 2) }}</td>
            </tr>
            @foreach($pricing['additions'] as $service => $amount)
                <tr>
                    <td>{{ ucfirst($service) }} Charges</td>
                    <td class="money">GBP {{ number_format((float) $amount, 2) }}</td>
                </tr>
            @endforeach
            <tr>
                <td><strong>Grand Total</strong></td>
                <td class="money"><strong>GBP {{ number_format($total, 2) }}</strong></td>
            </tr>
        </tbody>
    </table>
</section>
@endif

<section style="margin-top: 14px">
    <h2>Payment Details</h2>
    <table>
        <thead><tr><th>Method</th><th>Date</th><th>Reference</th><th>Card</th><th class="money">Amount</th></tr></thead>
        <tbody>
        @forelse($payments as $payment)
            <tr>
                <td>{{ $payment->method }}</td>
                <td>{{ $payment->payment_date }}</td>
                <td>{{ $payment->payment_reference ?: ($payment->reference_note ?: '-') }}</td>
                <td>{{ $payment->card_last4 ? '**** **** **** '.$payment->card_last4 : '-' }}</td>
                <td class="money">GBP {{ number_format((float) $payment->amount, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="5">No payment rows recorded.</td></tr>
        @endforelse
        </tbody>
    </table>
</section>

<table class="summary">
    <tr><td>Total Amount</td><td class="money">GBP {{ number_format($total, 2) }}</td></tr>
    <tr><td>Paid Amount</td><td class="money">GBP {{ number_format($paid, 2) }}</td></tr>
    <tr class="balance"><td>Balance / Pending</td><td class="money">GBP {{ number_format($balance, 2) }}</td></tr>
</table>

@if($booking->booking_note ?? null)
    <div class="notes"><strong>Booking Note:</strong> {{ $booking->booking_note }}</div>
@endif

@include('documents.terms')

<footer class="footer">
    116 Windsor Road, Ilford, Essex, IG1 1HQ, United Kingdom<br>
    Registered in the United Kingdom with Registration No. 12748896
</footer>
</body>
</html>
