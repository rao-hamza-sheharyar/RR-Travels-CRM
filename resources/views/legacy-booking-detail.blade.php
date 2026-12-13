@php
    $value = function (...$keys) use ($booking) {
        foreach ($keys as $key) {
            $item = $booking[$key] ?? null;
            if ($item !== null && $item !== '') {
                return $item;
            }
        }

        return null;
    };

    $money = fn ($amount) => '£'.number_format((float) ($amount ?: 0), 2);

    $date = function ($value) {
        if (!$value) return '-';

        try {
            return \Illuminate\Support\Carbon::parse($value)->format('d-M-Y');
        } catch (\Throwable) {
            return (string) $value;
        }
    };

    $dateTime = function ($value) {
        if (!$value) return '-';

        try {
            return \Illuminate\Support\Carbon::parse($value)->format('d-M-Y h:i A');
        } catch (\Throwable) {
            return (string) $value;
        }
    };

    $totalSale = (float) ($value('sale_price', 'total_amount', 'passenger_total') ?: 0);
    $paidAmount = (float) ($value('paid_amount') ?: 0);
    $balance = $totalSale - $paidAmount;

    $receivedRows = $payments->filter(
        fn ($row) => (float) ($row['amount'] ?? 0) >= 0
    );

    $adjustmentRows = $payments->filter(
        fn ($row) => (float) ($row['amount'] ?? 0) < 0
    );

    $services = array_filter(array_map(
        'trim',
        explode(',', (string) ($value('services') ?: 'Flight'))
    ));
@endphp

<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $booking['booking_no'] ?? 'Booking' }} - RR Travels CRM</title>

    <style>
        *{box-sizing:border-box}
        body{
            margin:0;
            background:#f3f6fa;
            color:#172033;
            font-family:Inter,Arial,sans-serif;
            font-size:14px;
        }
        .topbar{
            min-height:68px;
            display:flex;
            align-items:center;
            justify-content:space-between;
            padding:10px 28px;
            background:#1f2d3d;
            color:white;
            box-shadow:0 2px 10px rgba(15,23,42,.12);
        }
        .brand{
            display:flex;
            align-items:center;
            gap:12px;
            font-size:18px;
            font-weight:700;
        }
        .brand img{
            width:42px;
            height:42px;
            object-fit:contain;
            border-radius:7px;
            background:#fff;
        }
        .top-actions{
            display:flex;
            gap:10px;
            align-items:center;
        }
        .btn{
            display:inline-flex;
            align-items:center;
            justify-content:center;
            min-height:36px;
            padding:8px 14px;
            border:0;
            border-radius:6px;
            text-decoration:none;
            font-weight:600;
            cursor:pointer;
        }
        .btn-light{background:#fff;color:#182536}
        .btn-blue{background:#248bd6;color:#fff}
        .btn-green{background:#23a84f;color:#fff}
        .btn-grey{background:#e9eef5;color:#213047}
        .wrap{
            width:min(1380px,calc(100% - 32px));
            margin:24px auto 60px;
        }
        .page-title{
            display:flex;
            justify-content:space-between;
            align-items:center;
            gap:16px;
            margin-bottom:18px;
        }
        .page-title h1{
            margin:0;
            font-size:25px;
            color:#d11f27;
        }
        .status{
            padding:7px 13px;
            border-radius:999px;
            background:#e9f6ee;
            color:#178542;
            font-weight:700;
        }
        .card{
            margin-bottom:18px;
            background:#fff;
            border:1px solid #dfe5ed;
            border-radius:7px;
            box-shadow:0 2px 8px rgba(15,23,42,.04);
            overflow:hidden;
        }
        .card-title{
            margin:0;
            padding:14px 17px;
            background:#223145;
            color:#fff;
            font-size:17px;
            font-weight:700;
        }
        .card-title.light{
            background:#fff;
            color:#0099b8;
            border-bottom:1px solid #e4e9ef;
        }
        .grid{
            display:grid;
            grid-template-columns:repeat(4,minmax(0,1fr));
        }
        .field{
            min-height:76px;
            padding:15px 17px;
            border-bottom:1px solid #edf0f4;
        }
        .field b{
            display:block;
            margin-bottom:5px;
            color:#172033;
        }
        .field span{
            color:#202d40;
            word-break:break-word;
        }
        .service-list{
            display:flex;
            gap:7px;
            flex-wrap:wrap;
        }
        .service{
            padding:4px 8px;
            border-radius:4px;
            background:#eaf4ff;
            color:#1773b9;
            font-weight:600;
        }
        .tabs{
            display:flex;
            border-bottom:2px solid #223145;
            background:#f5f6f8;
        }
        .tab{
            padding:12px 18px;
            font-weight:700;
            border-right:1px solid #ccd3dc;
        }
        .tab.active{
            background:#223145;
            color:white;
        }
        .cost-grid{
            display:grid;
            grid-template-columns:repeat(4,minmax(0,1fr));
            padding:8px 12px;
        }
        .cost{
            padding:12px;
        }
        .cost b{
            display:block;
            margin-bottom:4px;
        }
        .green{color:#18a64a}
        .red{color:#e32828}
        table{
            width:100%;
            border-collapse:collapse;
        }
        th{
            padding:11px 12px;
            background:#223145;
            color:#fff;
            font-size:12px;
            text-align:left;
            white-space:nowrap;
        }
        td{
            padding:11px 12px;
            border-bottom:1px solid #dfe4ea;
            vertical-align:top;
        }
        .table-total td{
            font-weight:700;
            background:#fafbfd;
        }
        .note{
            padding:16px 18px;
            white-space:pre-wrap;
            line-height:1.55;
        }
        .docs{
            display:grid;
            grid-template-columns:repeat(3,minmax(0,1fr));
            gap:12px;
            padding:16px;
        }
        .doc{
            padding:14px;
            border:1px solid #dfe5ec;
            border-radius:7px;
            background:#fafbfd;
        }
        .doc-name{
            margin-bottom:10px;
            font-weight:700;
            word-break:break-all;
        }
        .doc-actions{
            display:flex;
            gap:7px;
            flex-wrap:wrap;
        }
        .empty{
            padding:24px;
            color:#6c7787;
            text-align:center;
        }
        .security{
            padding:12px 16px;
            margin-bottom:18px;
            border:1px solid #d7e7f7;
            border-radius:7px;
            background:#eff7ff;
            color:#36556f;
        }
        @media(max-width:900px){
            .grid,.cost-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
            .docs{grid-template-columns:1fr}
        }
        @media(max-width:560px){
            .grid,.cost-grid{grid-template-columns:1fr}
            .wrap{width:calc(100% - 20px)}
            .topbar{padding:10px 14px}
            .page-title{align-items:flex-start;flex-direction:column}
        }

        /* LEGACY_DUPLICATE_BUTTON_V1 */
        .duplicate-form{margin:0}
        .duplicate-pill{
            display:inline-flex;
            align-items:center;
            min-height:36px;
            padding:8px 12px;
            border-radius:6px;
            background:#e9f7ee;
            color:#168542;
            font-weight:700;
        }
        .duplicate-alert{
            margin:0 0 18px;
            padding:14px 16px;
            border:1px solid #b9e2c6;
            border-radius:7px;
            background:#edf9f1;
            color:#176b35;
            line-height:1.5;
        }
        .duplicate-alert strong{
            display:block;
            margin-bottom:3px;
        }

    </style>
</head>

<body>

<header class="topbar">
    <div class="brand">
        <img src="/images/rr-travels-logo.jpeg" alt="RR Travels">
        <span>RR Travels CRM — Booking Panel</span>
    </div>

    <div class="top-actions">
                @if($duplicateBooking)
                    <span class="duplicate-pill">
                        Latest: {{ $duplicateBooking->booking_no }}
                    </span>
                @endif

                @if($canDuplicate)
                    <form
                        class="duplicate-form"
                        method="POST"
                        action="{{ route('legacy-bookings.duplicate', ['legacyNo' => str_replace('LEGACY-', '', $booking['booking_no'] ?? '')]) }}"
                        onsubmit="return confirm('Create another new editable booking from this legacy booking? Historical receipts and payments will not be copied.');"
                    >
                        @csrf
                        <button
                            type="submit"
                            class="btn btn-green"
                        >
                            Duplicate to New Booking
                        </button>
                    </form>
                @endif
        <a href="/" class="btn btn-light">Back to CRM</a>
    </div>
</header>

<main class="wrap">
        @if(session('duplicate_notice'))
            <div class="duplicate-alert">
                <strong>
                    {{ session('duplicated_booking_no') ?: 'Booking created' }}
                </strong>
                {{ session('duplicate_notice') }}
            </div>
        @endif


    <div class="page-title">
        <h1>{{ $booking['booking_no'] ?? 'Booking' }}</h1>
        <span class="status">{{ $value('status') ?: 'Booking' }}</span>
    </div>

    <div class="security">
        Legacy booking data restored from the previous RR Travels Booking Panel.
        Full card numbers, security codes and passwords are intentionally not retained.
    </div>

    <section class="card">
        <h2 class="card-title light">Booking Details</h2>

        <div class="grid">
            <div class="field">
                <b>Booking Date</b>
                <span>{{ $date($value('booking_date', 'created_at')) }}</span>
            </div>

            <div class="field">
                <b>Brand</b>
                <span>{{ $value('brand_name', 'package_title') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Agent</b>
                <span>{{ $value('agent_name') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Services</b>
                <div class="service-list">
                    @forelse($services as $service)
                        <span class="service">{{ $service }}</span>
                    @empty
                        <span>-</span>
                    @endforelse
                </div>
            </div>
        </div>
    </section>

    <section class="card">
        <h2 class="card-title light">Customer Contacts</h2>

        <div class="grid">
            <div class="field">
                <b>Full Name</b>
                <span>{{ $value('customer_name') ?: ($customer['name'] ?? '-') }}</span>
            </div>

            <div class="field">
                <b>Mobile #</b>
                <span>{{ $value('customer_phone', 'phone_no') ?: ($customer['phone'] ?? '-') }}</span>
            </div>

            <div class="field">
                <b>Email</b>
                <span>{{ $value('customer_email', 'email') ?: ($customer['email'] ?? '-') }}</span>
            </div>

            <div class="field">
                <b>Source</b>
                <span>{{ $value('customer_source', 'source') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Address</b>
                <span>{{ $value('customer_address', 'address') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>City</b>
                <span>{{ $value('customer_city', 'city') ?: ($customer['city'] ?? '-') }}</span>
            </div>

            <div class="field">
                <b>PostCode</b>
                <span>{{ $value('postal_code', 'postcode') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Customer ID</b>
                <span>{{ $booking['customer_id'] ?? '-' }}</span>
            </div>
        </div>
    </section>

    <section class="card">
        <h2 class="card-title light">Receipt Details</h2>

        <div class="grid">
            <div class="field">
                <b>Paying By</b>
                <span>{{ $value('paying_by') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Due Date</b>
                <span>{{ $dateTime($value('due_date')) }}</span>
            </div>

            <div class="field">
                <b>Mode</b>
                <span>{{ $value('receipt_mode') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Card</b>
                <span>
                    @php
                        $last4 = $payments->pluck('card_last4')->filter()->first();
                    @endphp
                    {{ $last4 ? '•••• •••• •••• '.$last4 : 'Sensitive card data not retained' }}
                </span>
            </div>
        </div>
    </section>

    <section class="card">
        <div class="tabs">
            <div class="tab active">Flight Details</div>
            @if(stripos((string) $value('services'), 'hotel') !== false)
                <div class="tab">Hotel</div>
            @endif
            @if(
                stripos((string) $value('services'), 'transport') !== false
                || stripos((string) $value('services'), 'cab') !== false
            )
                <div class="tab">Transportation</div>
            @endif
        </div>

        <div class="grid">
            <div class="field">
                <b>Supplier</b>
                <span>{{ $value('flight_supplier') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Supplier Ref</b>
                <span>{{ $value('supplier_reference') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Supplier Agent</b>
                <span>{{ $value('supplier_agent') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Flight Type</b>
                <span>{{ $value('flight_type') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Departure Airport</b>
                <span>{{ $value('departure_airport') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Destination Airport</b>
                <span>{{ $value('destination_airport') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Via Airport</b>
                <span>{{ $value('via') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Airline</b>
                <span>{{ $value('airline') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>Departure Date</b>
                <span>{{ $date($value('departure_date')) }}</span>
            </div>

            <div class="field">
                <b>Return Date</b>
                <span>{{ $date($value('return_date')) }}</span>
            </div>

            <div class="field">
                <b>Flight Class</b>
                <span>{{ $value('cabin_class') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>PNR</b>
                <span>{{ $value('pnr', 'airline_confirmation') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>GDS</b>
                <span>{{ $value('gds') ?: '-' }}</span>
            </div>

            <div class="field">
                <b>PNR Expiry</b>
                <span>{{ $dateTime($value('pnr_expiry')) }}</span>
            </div>

            <div class="field">
                <b>Fare Expiry</b>
                <span>{{ $dateTime($value('fare_expiry')) }}</span>
            </div>

            <div class="field">
                <b>Ticket Details</b>
                <span>{{ $value('pnr_details', 'ticket_details') ?: '-' }}</span>
            </div>
        </div>
    </section>

    <section class="card">
        <h2 class="card-title light">
            Ticket Cost:
            <span class="green">{{ $money($value('ticket_cost')) }}</span>
        </h2>

        <div class="cost-grid">
            <div class="cost"><b>Basic</b>{{ $money($value('basic_cost')) }}</div>
            <div class="cost"><b>Tax</b>{{ $money($value('tax_cost')) }}</div>
            <div class="cost"><b>APC</b>{{ $money($value('apc_cost')) }}</div>
            <div class="cost"><b>SAFI</b>{{ $money($value('safi_cost')) }}</div>
            <div class="cost"><b>Bank</b>{{ $money($value('bank_fee')) }}</div>
            <div class="cost"><b>Card</b>{{ $money($value('card_fee')) }}</div>
            <div class="cost"><b>Additional</b>{{ $money($value('additional_expenses')) }}</div>
            <div class="cost"><b>Misc.</b>{{ $money($value('misc_fee')) }}</div>
        </div>
    </section>

    <section class="card">
        <h2 class="card-title">Passenger Details</h2>

        <div style="overflow:auto">
            <table>
                <thead>
                    <tr>
                        <th>Title</th>
                        <th>First Name</th>
                        <th>Mid</th>
                        <th>Surname</th>
                        <th>DOB</th>
                        <th>Type</th>
                        <th>Flight</th>
                        <th>Hotel</th>
                        <th>Cab</th>
                        <th>Fee</th>
                        <th>Total</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse($passengers as $passenger)
                        <tr>
                            <td>{{ $passenger['title'] ?? '-' }}</td>
                            <td>{{ $passenger['first_name'] ?? '-' }}</td>
                            <td>{{ $passenger['middle_name'] ?? '-' }}</td>
                            <td>{{ $passenger['surname'] ?? '-' }}</td>
                            <td>{{ $date($passenger['dob'] ?? null) }}</td>
                            <td>{{ $passenger['passenger_type'] ?? '-' }}</td>
                            <td>{{ $money($passenger['flight_amount'] ?? 0) }}</td>
                            <td>{{ $money($passenger['hotel_amount'] ?? 0) }}</td>
                            <td>{{ $money($passenger['cab_amount'] ?? 0) }}</td>
                            <td>{{ $money($passenger['fee_amount'] ?? 0) }}</td>
                            <td>{{ $money($passenger['total_amount'] ?? 0) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="empty">No passenger rows found.</td>
                        </tr>
                    @endforelse

                    <tr class="table-total">
                        <td colspan="9"></td>
                        <td>Total Sale Price</td>
                        <td>{{ $money($totalSale) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <h2 class="card-title">Receipts from Customer</h2>

        <div style="overflow:auto">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Receipt Date</th>
                        <th>Receipt Via</th>
                        <th>Reference</th>
                        <th>£ Received</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse($receivedRows as $payment)
                        <tr>
                            <td>{{ $payment['id'] ?? '-' }}</td>
                            <td>{{ $date($payment['payment_date'] ?? null) }}</td>
                            <td>{{ $payment['method'] ?? '-' }}</td>
                            <td>
                                {{ $payment['payment_reference']
                                    ?? $payment['reference_note']
                                    ?? '-' }}
                            </td>
                            <td>{{ $money($payment['amount'] ?? 0) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No transaction found.</td>
                        </tr>
                    @endforelse

                    <tr class="table-total">
                        <td colspan="3"></td>
                        <td>Total Amount Received</td>
                        <td>{{ $money($paidAmount) }}</td>
                    </tr>

                    <tr class="table-total">
                        <td colspan="3"></td>
                        <td>Amount Pending</td>
                        <td class="{{ $balance > 0 ? 'red' : 'green' }}">
                            {{ $money($balance) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    @if($adjustmentRows->isNotEmpty())
        <section class="card">
            <h2 class="card-title">Refunds / Adjustments</h2>

            <div style="overflow:auto">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Method</th>
                            <th>Reference</th>
                            <th>Amount</th>
                        </tr>
                    </thead>

                    <tbody>
                        @foreach($adjustmentRows as $payment)
                            <tr>
                                <td>{{ $payment['id'] ?? '-' }}</td>
                                <td>{{ $date($payment['payment_date'] ?? null) }}</td>
                                <td>{{ $payment['method'] ?? '-' }}</td>
                                <td>
                                    {{ $payment['payment_reference']
                                        ?? $payment['reference_note']
                                        ?? '-' }}
                                </td>
                                <td class="red">{{ $money($payment['amount'] ?? 0) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="card">
        <h2 class="card-title light">Booking Note</h2>
        <div class="note">{{ $value('booking_note') ?: 'No booking note.' }}</div>
    </section>

    <section class="card">
        <h2 class="card-title light">
            Legacy Uploaded Files — {{ $documents->count() }}
        </h2>

        @if($documents->isEmpty())
            <div class="empty">No uploaded file is linked with this booking.</div>
        @else
            <div class="docs">
                @foreach($documents as $document)
                    <div class="doc">
                        <div class="doc-name">
                            {{ $document['original_name'] ?? 'Document' }}
                        </div>

                        <div style="margin-bottom:10px;color:#667085">
                            {{ $document['document_type'] ?? 'File' }}
                        </div>

                        <div class="doc-actions">
                            <a
                                href="{{ $document['preview_url'] }}"
                                target="_blank"
                                class="btn btn-blue"
                            >
                                Preview
                            </a>

                            <a
                                href="{{ $document['download_url'] }}"
                                class="btn btn-grey"
                            >
                                Download
                            </a>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

</main>
</body>
</html>
