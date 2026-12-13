<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $sheet['sheet_no'] }} · Agent Profit Sheet</title>
    <style>
        @page { margin: 22px; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #10233f; font: 11px DejaVu Sans, sans-serif; }
        h1, h2, p { margin: 0; }
        .header { display: table; width: 100%; padding: 18px; color: #fff; background: #0f766e; border-radius: 10px; }
        .header > div { display: table-cell; vertical-align: middle; }
        .header .right { text-align: right; }
        .eyebrow { color: #ccfbf1; font-size: 9px; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; }
        h1 { margin-top: 5px; font-size: 22px; }
        .status { display: inline-block; padding: 6px 10px; color: #0f5132; background: #d1fae5; border-radius: 12px; font-size: 9px; font-weight: bold; text-transform: uppercase; }
        .meta { width: 100%; margin: 14px 0; border-collapse: separate; border-spacing: 8px 0; }
        .meta td { width: 25%; padding: 10px; background: #f4f7fb; border: 1px solid #dbe4ef; border-radius: 7px; }
        .meta span, .summary span { display: block; color: #64748b; font-size: 8px; font-weight: bold; text-transform: uppercase; }
        .meta strong, .summary strong { display: block; margin-top: 4px; font-size: 13px; }
        .summary { width: 100%; margin-bottom: 14px; border-collapse: collapse; }
        .summary td { padding: 9px; border: 1px solid #dbe4ef; }
        .summary .profit { color: #047857; background: #ecfdf5; }
        .warning { margin: 10px 0 14px; padding: 9px 12px; color: #92400e; background: #fffbeb; border: 1px solid #fde68a; border-radius: 6px; }
        table.lines { width: 100%; border-collapse: collapse; }
        .lines th { padding: 7px 5px; color: #fff; background: #183153; font-size: 8px; text-align: left; text-transform: uppercase; }
        .lines td { padding: 7px 5px; border-bottom: 1px solid #dbe4ef; vertical-align: top; }
        .lines tr:nth-child(even) td { background: #f8fafc; }
        .number { text-align: right; white-space: nowrap; }
        .incomplete { color: #b45309; font-weight: bold; }
        .excluded { color: #64748b; }
        .footer { margin-top: 14px; color: #64748b; font-size: 8px; }
        .approval { margin-top: 20px; }
        .approval td { width: 33%; padding: 8px 16px 0 0; }
        .line { height: 28px; border-bottom: 1px solid #64748b; }
    </style>
</head>
<body>
    <section class="header">
        <div>
            <p class="eyebrow">RR Travels · Finance Control</p>
            <h1>Monthly Agent Profit Sheet</h1>
        </div>
        <div class="right">
            <span class="status">{{ $sheet['status'] }}</span>
        </div>
    </section>

    <table class="meta">
        <tr>
            <td><span>Sheet number</span><strong>{{ $sheet['sheet_no'] }}</strong></td>
            <td><span>Report month</span><strong>{{ $sheet['month_label'] }}</strong></td>
            <td><span>Agent</span><strong>{{ $sheet['agent_name'] }}</strong></td>
            <td><span>Currency</span><strong>{{ $sheet['currency'] }}</strong></td>
        </tr>
    </table>

    <table class="summary">
        <tr>
            <td><span>Eligible bookings</span><strong>{{ $sheet['summary']['included_count'] }}</strong></td>
            <td><span>Total sales</span><strong>£{{ number_format((float) $sheet['summary']['sales_total'], 2) }}</strong></td>
            <td><span>Total paid</span><strong>£{{ number_format((float) $sheet['summary']['paid_total'], 2) }}</strong></td>
            <td><span>Outstanding</span><strong>£{{ number_format((float) $sheet['summary']['balance_total'], 2) }}</strong></td>
            <td><span>Cost + extras</span><strong>£{{ number_format((float) $sheet['summary']['cost_total'] + (float) $sheet['summary']['additional_cost_total'], 2) }}</strong></td>
            <td class="profit"><span>Gross profit</span><strong>£{{ number_format((float) $sheet['summary']['gross_profit_total'], 2) }}</strong></td>
        </tr>
    </table>

    @if ($sheet['summary']['incomplete_count'] > 0)
        <div class="warning">
            {{ $sheet['summary']['incomplete_count'] }} booking(s) have no recorded cost of sale.
            Their profit is excluded, and this sheet cannot be approved until the booking costs are completed and the draft is regenerated.
        </div>
    @endif

    <table class="lines">
        <thead>
            <tr>
                <th>Booking</th>
                <th>Date</th>
                <th>Service</th>
                <th>Status</th>
                <th class="number">Sale</th>
                <th class="number">Paid</th>
                <th class="number">Balance</th>
                <th class="number">Cost</th>
                <th class="number">Extras</th>
                <th class="number">Profit</th>
                <th>Data state</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($sheet['lines'] as $line)
                <tr class="{{ ! $line['included'] ? 'excluded' : '' }}">
                    <td><strong>{{ $line['booking_no'] }}</strong></td>
                    <td>{{ $line['booking_date'] }}</td>
                    <td>{{ $line['services'] ?: '—' }}</td>
                    <td>{{ $line['booking_status'] ?: '—' }}</td>
                    <td class="number">£{{ number_format((float) $line['sale_amount'], 2) }}</td>
                    <td class="number">£{{ number_format((float) $line['paid_amount'], 2) }}</td>
                    <td class="number">£{{ number_format((float) $line['balance_amount'], 2) }}</td>
                    <td class="number">£{{ number_format((float) $line['cost_of_sale'], 2) }}</td>
                    <td class="number">£{{ number_format((float) $line['additional_costs'], 2) }}</td>
                    <td class="number">
                        {{ $line['gross_profit'] === null ? '—' : '£' . number_format((float) $line['gross_profit'], 2) }}
                    </td>
                    <td class="{{ ! $line['cost_complete'] && $line['included'] ? 'incomplete' : '' }}">
                        {{ $line['exclusion_reason'] ?: ($line['cost_issue'] ?: 'Complete') }}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($sheet['notes'])
        <div class="warning"><strong>Finance note:</strong> {{ $sheet['notes'] }}</div>
    @endif

    @if ($sheet['rejection_reason'])
        <div class="warning"><strong>Admin rejection:</strong> {{ $sheet['rejection_reason'] }}</div>
    @endif

    <table class="approval" width="100%">
        <tr>
            <td><div class="line"></div>Prepared by Finance Team</td>
            <td><div class="line"></div>Approved by Admin</td>
            <td><div class="line"></div>Date</td>
        </tr>
    </table>

    <p class="footer">
        Sales priority: Total Amount; otherwise Sale Price; otherwise Passenger Total.
        Cost priority: Ticket Cost; otherwise Basic + Tax + APC + SAFI; otherwise Supplier Payable.
        Additional Expenses, Bank Fee, Card Fee, APC Payable and Misc Fee are then deducted.
        Generated from stored CRM booking records.
    </p>
</body>
</html>
