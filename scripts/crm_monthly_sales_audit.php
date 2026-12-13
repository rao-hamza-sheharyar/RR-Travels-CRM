<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$month = $argv[1] ?? '';

if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    fwrite(STDERR, "Usage: crm-sales-audit YYYY-MM\n");
    exit(1);
}

[$year, $monthNo] = array_map('intval', explode('-', $month));

$from = sprintf('%04d-%02d-01', $year, $monthNo);
$to = date(
    'Y-m-d',
    strtotime($from.' +1 month')
);

$outDir = dirname(__DIR__).'/storage/app/audits';

if (!is_dir($outDir)) {
    mkdir($outDir, 0700, true);
}

$csvDir = $outDir.'/.crm-audit-'.$month.'-'.getmypid();
mkdir($csvDir, 0700, true);

function cols(string $table): array
{
    return Schema::hasTable($table)
        ? Schema::getColumnListing($table)
        : [];
}

function has(string $table, string $column): bool
{
    return Schema::hasTable($table)
        && Schema::hasColumn($table, $column);
}

function firstExisting(array $columns, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $columns, true)) {
            return $candidate;
        }
    }

    return null;
}

function money(mixed $value): float
{
    if ($value === null || $value === '') {
        return 0.0;
    }

    if (is_numeric($value)) {
        return round((float) $value, 2);
    }

    $clean = preg_replace('/[^0-9.\-]/', '', (string) $value);

    return is_numeric($clean)
        ? round((float) $clean, 2)
        : 0.0;
}

function textValue(mixed $value): string
{
    if ($value === null) {
        return '';
    }

    if (is_scalar($value)) {
        return trim((string) $value);
    }

    return json_encode(
        $value,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?: '';
}

function csvWrite(
    string $path,
    array $headers,
    iterable $rows
): int {
    $fp = fopen($path, 'wb');

    if ($fp === false) {
        throw new RuntimeException("Cannot create {$path}");
    }

    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, $headers);

    $count = 0;

    foreach ($rows as $row) {
        $line = [];

        foreach ($headers as $header) {
            $line[] = textValue(
                is_array($row)
                    ? ($row[$header] ?? '')
                    : ($row->{$header} ?? '')
            );
        }

        fputcsv($fp, $line);
        $count++;
    }

    fclose($fp);

    return $count;
}

function parseLegacyId(string $value): string
{
    if (preg_match('/^([^|]+)\|duplicate\|\d+$/', $value, $m)) {
        return trim($m[1]);
    }

    return trim($value);
}

$bookingCols = cols('bookings');
$paymentCols = cols('booking_payment_rows');
$legacyCols = cols('legacy_booking_archives');
$mapCols = cols('legacy_panel_import_map');

if (!$bookingCols) {
    throw new RuntimeException('bookings table not found.');
}

if (!$legacyCols) {
    throw new RuntimeException(
        'legacy_booking_archives table not found.'
    );
}

$legacyNumberCol = firstExisting(
    $legacyCols,
    [
        'legacy_booking_no',
        'booking_no',
        'booking_number',
        'reference',
        'id',
    ]
);

$legacyDateCol = firstExisting(
    $legacyCols,
    [
        'booking_date',
        'booking_date_raw',
        'sale_date',
        'created_at',
    ]
);

$legacyTotalCol = firstExisting(
    $legacyCols,
    [
        'sale_price',
        'total_amount',
        'booking_total',
        'total',
        'derived_passenger_total',
        'grand_total',
    ]
);

$legacyPaidCol = firstExisting(
    $legacyCols,
    [
        'paid_amount',
        'amount_paid',
        'total_paid',
        'paid',
    ]
);

$legacyStatusCol = firstExisting(
    $legacyCols,
    [
        'booking_status',
        'status',
    ]
);

$legacyAgentCol = firstExisting(
    $legacyCols,
    [
        'agent_name',
        'agent',
        'created_by_name',
        'consultant',
    ]
);

$legacyCustomerCol = firstExisting(
    $legacyCols,
    [
        'customer_name',
        'passenger_name',
        'lead_passenger',
        'client_name',
        'name',
    ]
);

$duplicateMaps = collect();

if (
    Schema::hasTable('legacy_panel_import_map')
    && in_array('entity', $mapCols, true)
    && in_array('legacy_id', $mapCols, true)
    && in_array('local_id', $mapCols, true)
) {
    $duplicateMaps = DB::table('legacy_panel_import_map')
        ->where('entity', 'booking_duplicate')
        ->orderBy('id')
        ->get();
}

$mapByBookingId = [];

foreach ($duplicateMaps as $map) {
    $mapByBookingId[(int) $map->local_id] = [
        'legacy_id' => parseLegacyId(
            (string) $map->legacy_id
        ),
        'map_id' => (int) $map->id,
        'raw_legacy_id' => (string) $map->legacy_id,
    ];
}

/*
|--------------------------------------------------------------------------
| Current CRM bookings for selected SALES month
|--------------------------------------------------------------------------
|
| Sale month = bookings.booking_date.
| created_at is intentionally not used as the accounting sale date.
|
*/

$crmBookings = DB::table('bookings')
    ->whereNull(
        in_array('deleted_at', $bookingCols, true)
            ? 'deleted_at'
            : DB::raw('NULL')
    );

if (!in_array('deleted_at', $bookingCols, true)) {
    $crmBookings = DB::table('bookings');
}

if (!in_array('booking_date', $bookingCols, true)) {
    throw new RuntimeException(
        'bookings.booking_date is required for monthly sales audit.'
    );
}

$crmBookings = $crmBookings
    ->where('booking_date', '>=', $from)
    ->where('booking_date', '<', $to)
    ->orderBy('booking_date')
    ->orderBy('id')
    ->get();

$paymentSums = collect();

if (
    Schema::hasTable('booking_payment_rows')
    && in_array('booking_id', $paymentCols, true)
    && in_array('amount', $paymentCols, true)
) {
    $paymentSums = DB::table('booking_payment_rows')
        ->selectRaw(
            'booking_id, SUM(COALESCE(amount,0)) AS total_paid'
        )
        ->groupBy('booking_id')
        ->pluck('total_paid', 'booking_id');
}

$crmAuditRows = [];
$newCrmSales = 0.0;
$legacyDuplicateCrmValue = 0.0;

foreach ($crmBookings as $booking) {
    $b = (array) $booking;
    $bookingId = (int) $booking->id;

    $bookingNo = trim(
        (string) ($b['booking_no'] ?? '')
    );

    $isLegacyImport = preg_match(
        '/^LEGACY-(.+)$/i',
        $bookingNo,
        $legacyImportMatch
    ) === 1;

    $isLegacyDuplicate = isset(
        $mapByBookingId[$bookingId]
    );

    if ($isLegacyDuplicate) {
        $legacyId =
            $mapByBookingId[$bookingId]['legacy_id'];
        $sourceClassification =
            'Legacy -> CRM Working Duplicate';
    } elseif ($isLegacyImport) {
        $legacyId = trim($legacyImportMatch[1]);
        $sourceClassification =
            'Legacy Imported Shadow';
    } else {
        $legacyId = '';
        $sourceClassification =
            'Genuine New CRM';
    }

    $sale = money(
        $b['sale_price']
            ?? $b['total_amount']
            ?? 0
    );

    $paid = money(
        $paymentSums[$bookingId]
            ?? $b['paid_amount']
            ?? 0
    );

    if ($isLegacyDuplicate) {
        $legacyDuplicateCrmValue += $sale;
    } elseif (!$isLegacyImport) {
        $newCrmSales += $sale;
    }

    $crmAuditRows[] = [
        'Source Classification' =>
            $sourceClassification,
        'Legacy Booking ID' => $legacyId,
        'CRM Booking ID' => $bookingId,
        'CRM Booking No' =>
            (string) ($b['booking_no'] ?? ''),
        'Booking Date' =>
            (string) ($b['booking_date'] ?? ''),
        'Customer' =>
            (string) ($b['customer_name'] ?? ''),
        'Agent' =>
            (string) ($b['agent_name'] ?? ''),
        'Status' =>
            (string) ($b['status'] ?? ''),
        'Services' =>
            (string) ($b['services'] ?? ''),
        'PAX' =>
            (string) ($b['pax'] ?? ''),
        'Destination' =>
            (string) ($b['destination'] ?? ''),
        'Sale Amount' =>
            number_format($sale, 2, '.', ''),
        'Payments Recorded' =>
            number_format($paid, 2, '.', ''),
        'Balance' =>
            number_format(
                round($sale - $paid, 2),
                2,
                '.',
                ''
            ),
        'Supplier Payable' =>
            number_format(
                money($b['supplier_payable'] ?? 0)
                + money($b['visa_supplier_payable'] ?? 0),
                2,
                '.',
                ''
            ),
        'Ticket Cost' =>
            number_format(
                money($b['ticket_cost'] ?? 0),
                2,
                '.',
                ''
            ),
        'Created At' =>
            (string) ($b['created_at'] ?? ''),
    ];
}

/*
|--------------------------------------------------------------------------
| Legacy records
|--------------------------------------------------------------------------
|
| Preserve raw legacy data.
| Month filtering uses discovered legacy booking date column.
| No customer-name matching is ever used for duplicate detection.
|
*/

$legacyRows = collect();

if ($legacyDateCol !== null) {
    $legacyRows = DB::table('legacy_booking_archives')
        ->orderBy('id')
        ->get()
        ->filter(function ($row) use (
            $legacyDateCol,
            $from,
            $to
        ): bool {
            $raw = trim(
                (string) ($row->{$legacyDateCol} ?? '')
            );

            if ($raw === '') {
                return false;
            }

            $ts = strtotime($raw);

            if ($ts === false) {
                return false;
            }

            $date = date('Y-m-d', $ts);

            return $date >= $from && $date < $to;
        })
        ->values();
}

$legacyMapByLegacyId = [];

foreach ($duplicateMaps as $map) {
    $legacyId = parseLegacyId(
        (string) $map->legacy_id
    );

    $legacyMapByLegacyId[$legacyId][] = (int) $map->local_id;
}

$legacyAuditRows = [];
$legacyMonthValue = 0.0;
$legacyMappedValue = 0.0;
$legacyUnmappedValue = 0.0;

foreach ($legacyRows as $legacy) {
    $l = (array) $legacy;

    $legacyNo = $legacyNumberCol !== null
        ? textValue($l[$legacyNumberCol] ?? '')
        : textValue($l['id'] ?? '');

    $legacyValue = $legacyTotalCol !== null
        ? money($l[$legacyTotalCol] ?? 0)
        : 0.0;

    $legacyPaid = $legacyPaidCol !== null
        ? money($l[$legacyPaidCol] ?? 0)
        : 0.0;

    $mappedIds = $legacyMapByLegacyId[$legacyNo] ?? [];
    $mappedNos = [];

    if ($mappedIds) {
        $mappedNos = DB::table('bookings')
            ->whereIn('id', $mappedIds)
            ->orderBy('id')
            ->pluck('booking_no')
            ->all();
    }

    $legacyMonthValue += $legacyValue;

    if ($mappedIds) {
        $legacyMappedValue += $legacyValue;
    } else {
        $legacyUnmappedValue += $legacyValue;
    }

    $legacyAuditRows[] = [
        'Legacy ID' => $legacyNo,
        'Legacy Row ID' =>
            textValue($l['id'] ?? ''),
        'Booking Date Raw' =>
            $legacyDateCol !== null
                ? textValue($l[$legacyDateCol] ?? '')
                : '',
        'Customer' =>
            $legacyCustomerCol !== null
                ? textValue($l[$legacyCustomerCol] ?? '')
                : '',
        'Agent' =>
            $legacyAgentCol !== null
                ? textValue($l[$legacyAgentCol] ?? '')
                : '',
        'Status' =>
            $legacyStatusCol !== null
                ? textValue($l[$legacyStatusCol] ?? '')
                : '',
        'Legacy Sale Amount' =>
            number_format($legacyValue, 2, '.', ''),
        'Legacy Paid Amount' =>
            number_format($legacyPaid, 2, '.', ''),
        'CRM Duplicate IDs' =>
            implode(', ', $mappedIds),
        'CRM Duplicate Nos' =>
            implode(', ', $mappedNos),
        'Mapping Status' =>
            $mappedIds
                ? 'Mapped to CRM duplicate'
                : 'Legacy only / not duplicated',
    ];
}

/*
|--------------------------------------------------------------------------
| Payments occurring during selected month
|--------------------------------------------------------------------------
*/

$paymentAuditRows = [];
$monthlyPaymentTotal = 0.0;

if (
    Schema::hasTable('booking_payment_rows')
    && in_array('payment_date', $paymentCols, true)
) {
    $payments = DB::table('booking_payment_rows as p')
        ->leftJoin(
            'bookings as b',
            'b.id',
            '=',
            'p.booking_id'
        )
        ->where('p.payment_date', '>=', $from)
        ->where('p.payment_date', '<', $to)
        ->orderBy('p.payment_date')
        ->orderBy('p.id')
        ->select([
            'p.*',
            'b.booking_no',
            'b.customer_name',
            'b.agent_name',
        ])
        ->get();

    foreach ($payments as $payment) {
        $p = (array) $payment;
        $bookingId = (int) ($p['booking_id'] ?? 0);
        $amount = money($p['amount'] ?? 0);

        $monthlyPaymentTotal += $amount;

        $journalId =
            (int) ($p['finance_journal_entry_id'] ?? 0);

        $paymentReference =
            textValue($p['payment_reference'] ?? '');

        $auditStatus =
            $journalId > 0
                ? 'Direct Journal Linked'
                : 'Historical / Unlinked Payment';

        if ($amount < 0) {
            $auditStatus .= ' / Negative Adjustment';
        }

        $paymentAuditRows[] = [
            'Audit Status' =>
                $auditStatus,
            'Payment Row ID' =>
                textValue($p['id'] ?? ''),
            'Payment Date' =>
                textValue($p['payment_date'] ?? ''),
            'CRM Booking ID' =>
                $bookingId,
            'CRM Booking No' =>
                textValue($p['booking_no'] ?? ''),
            'Customer' =>
                textValue($p['customer_name'] ?? ''),
            'Agent' =>
                textValue($p['agent_name'] ?? ''),
            'Legacy Duplicate' =>
                isset($mapByBookingId[$bookingId])
                    ? 'YES'
                    : 'NO',
            'Legacy Booking ID' =>
                $mapByBookingId[$bookingId]['legacy_id']
                    ?? '',
            'Method' =>
                textValue($p['method'] ?? ''),
            'Amount' =>
                number_format($amount, 2, '.', ''),
            'Transaction Head ID' =>
                textValue(
                    $p['transaction_head_id'] ?? ''
                ),
            'Finance Journal Entry ID' =>
                textValue(
                    $p['finance_journal_entry_id'] ?? ''
                ),
            'Payment Reference' =>
                $paymentReference,
            'Reference / Description' =>
                textValue(
                    $p['reference_note'] ?? ''
                ),
            'Bank Book Sync Key' =>
                textValue(
                    $p['bank_book_sync_key'] ?? ''
                ),
        ];
    }
}

/*
|--------------------------------------------------------------------------
| Finance journal reconciliation for monthly payments
|--------------------------------------------------------------------------
*/

$journalRows = [];
$exceptions = [];

foreach ($paymentAuditRows as $payment) {
    $journalId = (int) (
        $payment['Finance Journal Entry ID']
        ?: 0
    );

    if ($journalId <= 0) {
        continue;
    }

    $entry = DB::table('finance_journal_entries')
        ->where('id', $journalId)
        ->first();

    if (!$entry) {
        $exceptions[] = [
            'Type' => 'MISSING_JOURNAL',
            'Booking' => $payment['CRM Booking No'],
            'Reference' => $payment['Payment Reference'],
            'Amount' => $payment['Amount'],
            'Details' =>
                "Journal ID {$journalId} does not exist.",
        ];

        continue;
    }

    $lines = DB::table('finance_journal_lines as l')
        ->leftJoin(
            'finance_transaction_heads as h',
            'h.id',
            '=',
            'l.transaction_head_id'
        )
        ->where('l.journal_entry_id', $journalId)
        ->orderBy('l.line_no')
        ->select([
            'l.*',
            'h.name as head_name',
        ])
        ->get();

    $debit = 0.0;
    $credit = 0.0;

    foreach ($lines as $line) {
        $amount = money($line->amount);

        if (strtolower((string) $line->side) === 'debit') {
            $debit += $amount;
        }

        if (strtolower((string) $line->side) === 'credit') {
            $credit += $amount;
        }

        $journalRows[] = [
            'Payment Row ID' =>
                $payment['Payment Row ID'],
            'Booking No' =>
                $payment['CRM Booking No'],
            'Payment Date' =>
                $payment['Payment Date'],
            'Payment Amount' =>
                $payment['Amount'],
            'Journal ID' =>
                $journalId,
            'Journal No' =>
                textValue($entry->entry_no ?? ''),
            'Journal Date' =>
                textValue(
                    $entry->transaction_date ?? ''
                ),
            'Journal Status' =>
                textValue($entry->status ?? ''),
            'Line No' =>
                textValue($line->line_no ?? ''),
            'Side' =>
                textValue($line->side ?? ''),
            'Head ID' =>
                textValue(
                    $line->transaction_head_id ?? ''
                ),
            'Head' =>
                textValue($line->head_name ?? ''),
            'Line Amount' =>
                number_format($amount, 2, '.', ''),
            'Memo' =>
                textValue($line->memo ?? ''),
        ];
    }

    if (
        strtolower((string) ($entry->status ?? ''))
            !== 'approved'
    ) {
        $exceptions[] = [
            'Type' => 'JOURNAL_NOT_APPROVED',
            'Booking' => $payment['CRM Booking No'],
            'Reference' =>
                textValue($entry->entry_no ?? ''),
            'Amount' => $payment['Amount'],
            'Details' =>
                'Linked journal is not approved.',
        ];
    }

    if (abs($debit - $credit) >= 0.005) {
        $exceptions[] = [
            'Type' => 'UNBALANCED_JOURNAL',
            'Booking' => $payment['CRM Booking No'],
            'Reference' =>
                textValue($entry->entry_no ?? ''),
            'Amount' => $payment['Amount'],
            'Details' =>
                'Debit '
                .number_format($debit, 2)
                .' != Credit '
                .number_format($credit, 2),
        ];
    }
}

/*
|--------------------------------------------------------------------------
| Duplicate-map integrity
|--------------------------------------------------------------------------
*/

foreach ($duplicateMaps as $map) {
    $exists = DB::table('bookings')
        ->where('id', $map->local_id)
        ->exists();

    if (!$exists) {
        $exceptions[] = [
            'Type' => 'BROKEN_LEGACY_DUPLICATE_MAP',
            'Booking' => '',
            'Reference' =>
                textValue($map->legacy_id),
            'Amount' => '',
            'Details' =>
                'Mapped CRM booking ID '
                .$map->local_id
                .' does not exist.',
        ];
    }
}

/*
|--------------------------------------------------------------------------
| Raw legacy rows
|--------------------------------------------------------------------------
*/

$rawLegacyHeaders = $legacyCols;
$rawLegacyRows = $legacyRows->map(
    fn ($row): array => (array) $row
)->all();

/*
|--------------------------------------------------------------------------
| Summary
|--------------------------------------------------------------------------
*/

$directJournalPaymentCount = count(
    array_filter(
        $paymentAuditRows,
        fn (array $row): bool =>
            str_starts_with(
                (string) ($row['Audit Status'] ?? ''),
                'Direct Journal Linked'
            )
    )
);

$historicalUnlinkedPaymentCount = count(
    $paymentAuditRows
) - $directJournalPaymentCount;

$negativePaymentCount = count(
    array_filter(
        $paymentAuditRows,
        fn (array $row): bool =>
            money($row['Amount'] ?? 0) < 0
    )
);

$legacyImportedShadowValue = 0.0;
$legacyImportedShadowCount = 0;

foreach ($crmAuditRows as $row) {
    if (
        ($row['Source Classification'] ?? '')
        === 'Legacy Imported Shadow'
    ) {
        $legacyImportedShadowCount++;
        $legacyImportedShadowValue += money(
            $row['Sale Amount'] ?? 0
        );
    }
}

/*
 * MONTHLY_CLOSING_PNL_V1
 *
 * Legacy Booking is historical/reference data only.
 * Active operational and accounting records live in the new CRM.
 *
 * Monthly Sales / Cost / Profit therefore come from the same
 * FinanceLedgerService used by the CRM Finance Ledger.
 * Legacy values remain visible only for reconciliation.
 */
$financeClosing = app(
    \App\Services\FinanceLedgerService::class
)->summary(
    $from,
    date('Y-m-d', strtotime($to.' -1 day'))
);

/*
 * INDEPENDENT_BOOKING_LEVEL_PNL_V1
 *
 * Sales and cost are calculated directly from active CRM booking rows.
 * LEGACY-* imported shadows are historical/reference records only.
 * Legacy -> CRM working duplicates remain active CRM records.
 */
$auditedMonthlySales = 0.0;
$monthlyCostOfSales = 0.0;
$monthlyPnlBookingCount = 0;
$zeroSalePositiveCostCount = 0;
$zeroSalePositiveCostValue = 0.0;

foreach ($crmBookings as $booking) {
    $b = (array) $booking;
    $bookingNo = trim((string) ($b['booking_no'] ?? ''));

    if (preg_match('/^LEGACY-/i', $bookingNo) === 1) {
        continue;
    }

    $sale = money(
        $b['sale_price']
            ?? $b['total_amount']
            ?? 0
    );

    $flightSupplier = money(
        $b['supplier_payable'] ?? 0
    );

    $visaSupplier = money(
        $b['visa_supplier_payable'] ?? 0
    );

    $cost = round(
        $flightSupplier + $visaSupplier,
        2
    );

    $auditedMonthlySales += $sale;
    $monthlyCostOfSales += $cost;
    $monthlyPnlBookingCount++;

    if ($sale <= 0 && $cost > 0) {
        $zeroSalePositiveCostCount++;
        $zeroSalePositiveCostValue += $cost;
    }
}

$auditedMonthlySales =
    round($auditedMonthlySales, 2);

$monthlyCostOfSales =
    round($monthlyCostOfSales, 2);

$monthlyGrossProfit =
    round(
        $auditedMonthlySales - $monthlyCostOfSales,
        2
    );

$monthlyApprovedExpenses =
    money($financeClosing['approved_expenses'] ?? 0);

/*
 * INDEPENDENT_BOOKING_LEVEL_NET_PROFIT_V1
 *
 * Net Profit must follow the independently audited booking-level
 * Gross Profit rather than FinanceLedgerService gross/net figures.
 */
$monthlyNetProfit =
    round(
        $monthlyGrossProfit - $monthlyApprovedExpenses,
        2
    );

$monthlyCustomerReceipts =
    money($financeClosing['customer_receipts'] ?? 0);

$monthlySupplierPayments =
    money($financeClosing['supplier_payments'] ?? 0);

$monthlySalesOutstanding =
    round(
        $auditedMonthlySales - $monthlyCustomerReceipts,
        2
    );

$grossMarginPercent =
    $auditedMonthlySales > 0
        ? round(
            ($monthlyGrossProfit / $auditedMonthlySales) * 100,
            2
        )
        : 0.0;

$netMarginPercent =
    $auditedMonthlySales > 0
        ? round(
            ($monthlyNetProfit / $auditedMonthlySales) * 100,
            2
        )
        : 0.0;

$summaryRows = [
    [
        'Metric' => 'Audit Month',
        'Value' => $month,
        'Meaning' =>
            'Selected calendar month',
    ],
    [
        'Metric' => 'Period Start',
        'Value' => $from,
        'Meaning' => 'Inclusive',
    ],
    [
        'Metric' => 'Period End',
        'Value' => $to,
        'Meaning' => 'Exclusive',
    ],
    [
        'Metric' => 'CRM bookings dated in month',
        'Value' => count($crmAuditRows),
        'Meaning' =>
            'bookings.booking_date',
    ],
    [
        'Metric' => 'MONTHLY CLOSING - ACTIVE CRM SALES',
        'Value' =>
            number_format($auditedMonthlySales, 2, '.', ''),
        'Meaning' =>
            'Authoritative New CRM sales for the selected month; '
            .'Legacy archive values are not added to sales',
    ],
    [
        'Metric' => 'Cost of Sales',
        'Value' =>
            number_format($monthlyCostOfSales, 2, '.', ''),
        'Meaning' =>
            'Direct booking-level supplier payable plus Visa supplier '
            .'payable; Legacy imported shadows excluded',
    ],
    [
        'Metric' => 'GROSS PROFIT',
        'Value' =>
            number_format($monthlyGrossProfit, 2, '.', ''),
        'Meaning' =>
            'Active CRM Sales minus Cost of Sales',
    ],
    [
        'Metric' => 'Gross Profit Margin %',
        'Value' =>
            number_format($grossMarginPercent, 2, '.', '').'%',
        'Meaning' =>
            'Gross Profit divided by Active CRM Sales',
    ],
    [
        'Metric' => 'Approved Operating Expenses',
        'Value' =>
            number_format(
                $monthlyApprovedExpenses,
                2,
                '.',
                ''
            ),
        'Meaning' =>
            'Approved finance_expenses dated in selected month',
    ],
    [
        'Metric' => 'NET PROFIT / LOSS',
        'Value' =>
            number_format($monthlyNetProfit, 2, '.', ''),
        'Meaning' =>
            'Gross Profit minus Approved Operating Expenses',
    ],
    [
        'Metric' => 'Net Profit Margin %',
        'Value' =>
            number_format($netMarginPercent, 2, '.', '').'%',
        'Meaning' =>
            'Net Profit divided by Active CRM Sales',
    ],
    [
        'Metric' => 'Customer Receipts / Collections',
        'Value' =>
            number_format(
                $monthlyCustomerReceipts,
                2,
                '.',
                ''
            ),
        'Meaning' =>
            'Customer payments received during selected month',
    ],
    [
        'Metric' => 'Monthly Sales minus Monthly Collections',
        'Value' =>
            number_format(
                $monthlySalesOutstanding,
                2,
                '.',
                ''
            ),
        'Meaning' =>
            'Cash-flow timing comparison only. Collections may relate '
            .'to bookings from other sales months; this is NOT customer '
            .'outstanding balance and is NOT part of profit calculation',
    ],
    [
        'Metric' => 'Supplier Payments in Month',
        'Value' =>
            number_format(
                $monthlySupplierPayments,
                2,
                '.',
                ''
            ),
        'Meaning' =>
            'Approved supplier payments dated in selected month',
    ],
    [
        'Metric' => 'Finance Ledger Booking Count',
        'Value' =>
            $monthlyPnlBookingCount,
        'Meaning' =>
            'Active CRM bookings included directly from booking-level '
            .'monthly P&L; LEGACY-* imported shadows excluded',
    ],
    [
        'Metric' => 'Zero-sale bookings with positive cost',
        'Value' => $zeroSalePositiveCostCount,
        'Meaning' =>
            'Audit warning: active CRM records with sale <= 0 and '
            .'supplier cost > 0; review before closing accounts',
    ],
    [
        'Metric' => 'Cost on zero-sale bookings',
        'Value' =>
            number_format(
                $zeroSalePositiveCostValue,
                2,
                '.',
                ''
            ),
        'Meaning' =>
            'Audit warning amount included in booking-level cost; '
            .'not silently removed from P&L',
    ],
    [
        'Metric' => 'Legacy records dated in month',
        'Value' => count($legacyAuditRows),
        'Meaning' =>
            'REFERENCE ONLY - historical Legacy archive records; '
            .'not added to monthly CRM sales',
    ],
    [
        'Metric' => 'Legacy archive value',
        'Value' =>
            number_format($legacyMonthValue, 2, '.', ''),
        'Meaning' =>
            'REFERENCE ONLY - excluded from Sales, Gross Profit '
            .'and Net Profit calculations',
    ],
    [
        'Metric' => 'Legacy imported shadows in CRM',
        'Value' => $legacyImportedShadowCount,
        'Meaning' =>
            'Traceability only; active accounting remains in CRM',
    ],
    [
        'Metric' => 'Legacy imported shadow value',
        'Value' =>
            number_format(
                $legacyImportedShadowValue,
                2,
                '.',
                ''
            ),
        'Meaning' =>
            'Reference/reconciliation only',
    ],
    [
        'Metric' =>
            'CRM value of Legacy duplicates dated in month',
        'Value' =>
            number_format(
                $legacyDuplicateCrmValue,
                2,
                '.',
                ''
            ),
        'Meaning' =>
            'Active CRM records originating from Legacy; not '
            .'added a second time as Legacy sales',
    ],
    [
        'Metric' => 'Legacy mapped value',
        'Value' =>
            number_format($legacyMappedValue, 2, '.', ''),
        'Meaning' =>
            'Legacy records having explicit CRM duplicate map',
    ],
    [
        'Metric' => 'Legacy unmapped value',
        'Value' =>
            number_format($legacyUnmappedValue, 2, '.', ''),
        'Meaning' =>
            'Legacy records not yet explicitly duplicated',
    ],
    [
        'Metric' => 'Payments received in month',
        'Value' =>
            number_format(
                $monthlyPaymentTotal,
                2,
                '.',
                ''
            ),
        'Meaning' =>
            'booking_payment_rows.payment_date',
    ],
    [
        'Metric' => 'Payment rows in month',
        'Value' => count($paymentAuditRows),
        'Meaning' =>
            'Cash collection count, not booking count',
    ],
    [
        'Metric' => 'Direct journal-linked payments',
        'Value' => $directJournalPaymentCount,
        'Meaning' =>
            'Monthly payment rows carrying finance_journal_entry_id',
    ],
    [
        'Metric' => 'Historical / unlinked payments',
        'Value' => $historicalUnlinkedPaymentCount,
        'Meaning' =>
            'Valid payment records without a direct journal ID; '
            .'reported separately, not treated as an automatic error',
    ],
    [
        'Metric' => 'Negative payment adjustments',
        'Value' => $negativePaymentCount,
        'Meaning' =>
            'Negative monthly payment rows requiring finance awareness',
    ],
    [
        'Metric' => 'Genuine exceptions requiring review',
        'Value' => count($exceptions),
        'Meaning' =>
            'Broken/missing linked journals, unbalanced journals, '
            .'non-approved journals or broken Legacy mappings',
    ],
    [
        'Metric' => 'Legacy duplicate maps (all time)',
        'Value' => count($duplicateMaps),
        'Meaning' =>
            'Explicit source-of-truth mappings',
    ],
];

csvWrite(
    $csvDir.'/01_Executive_Summary.csv',
    ['Metric', 'Value', 'Meaning'],
    $summaryRows
);

/*
|--------------------------------------------------------------------------
| CRM MONTHLY SALES - AUTOMATIC CLOSING TOTALS
|--------------------------------------------------------------------------
|
| Presentation-only rows appended to the exported sales sheet.
| Original $crmAuditRows remain untouched so audit calculations/counts
| cannot be affected by these closing rows.
|
*/
$crmMonthlySalesExportRows = $crmAuditRows;

$closingRow = static function (
    string $label,
    $value,
    string $meaning = ''
): array {
    return [
        'Source Classification' => 'MONTHLY TOTAL & PROFIT / LOSS',
        'Legacy Booking ID' => '',
        'CRM Booking ID' => '',
        'CRM Booking No' => $label,
        'Booking Date' => '',
        'Customer' => $meaning,
        'Agent' => '',
        'Status' => '',
        'Services' => '',
        'PAX' => '',
        'Destination' => '',
        'Sale Amount' => is_numeric($value)
            ? number_format((float) $value, 2, '.', '')
            : (string) $value,
        'Payments Recorded' => '',
        'Balance' => '',
        'Supplier Payable' => '',
        'Ticket Cost' => '',
        'Created At' => '',
    ];
};

$crmMonthlySalesExportRows[] = $closingRow(
    '--- '.$month.' MONTHLY CLOSING ---',
    '',
    'Automatic month-end summary. Legacy archive originals are excluded.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'ACTIVE CRM BOOKINGS',
    $monthlyPnlBookingCount,
    'Number of active CRM bookings included in monthly P&L.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'TOTAL ACTIVE SALES',
    $auditedMonthlySales,
    'Booking-level sales for active CRM records in this month.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'DIRECT COST OF SALES',
    $monthlyCostOfSales,
    'Supplier payable plus Visa supplier payable; no Legacy archive double count.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'GROSS PROFIT / LOSS',
    $monthlyGrossProfit,
    'Total Active Sales minus Direct Cost of Sales.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'APPROVED OPERATING EXPENSES',
    $monthlyApprovedExpenses,
    'Approved operating expenses dated in the selected month.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'NET PROFIT / LOSS',
    $monthlyNetProfit,
    'Gross Profit/Loss minus Approved Operating Expenses.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'CUSTOMER COLLECTIONS',
    $monthlyCustomerReceipts,
    'Cash collected during this month; shown separately from profit.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'SUPPLIER PAYMENTS',
    $monthlySupplierPayments,
    'Approved supplier cash payments during this month.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'ZERO-SALE / POSITIVE-COST WARNINGS',
    $zeroSalePositiveCostCount,
    'Bookings requiring review before final accounts are closed.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'COST ON WARNING BOOKINGS',
    $zeroSalePositiveCostValue,
    'Cost currently included where booking sale value is zero.'
);

$crmMonthlySalesExportRows[] = $closingRow(
    'LEGACY ACCOUNTING RULE',
    'REFERENCE ONLY',
    'LEGACY-* archive originals are historical only and excluded from monthly Sales and P&L.'
);

csvWrite(
    $csvDir.'/02_CRM_Monthly_Sales.csv',
    [
        'Source Classification',
        'Legacy Booking ID',
        'CRM Booking ID',
        'CRM Booking No',
        'Booking Date',
        'Customer',
        'Agent',
        'Status',
        'Services',
        'PAX',
        'Destination',
        'Sale Amount',
        'Payments Recorded',
        'Balance',
        'Supplier Payable',
        'Ticket Cost',
        'Created At',
    ],
    $crmMonthlySalesExportRows
);

csvWrite(
    $csvDir.'/03_Legacy_Reconciliation.csv',
    [
        'Legacy ID',
        'Legacy Row ID',
        'Booking Date Raw',
        'Customer',
        'Agent',
        'Status',
        'Legacy Sale Amount',
        'Legacy Paid Amount',
        'CRM Duplicate IDs',
        'CRM Duplicate Nos',
        'Mapping Status',
    ],
    $legacyAuditRows
);

csvWrite(
    $csvDir.'/04_Payments.csv',
    [
        'Audit Status',
        'Payment Row ID',
        'Payment Date',
        'CRM Booking ID',
        'CRM Booking No',
        'Customer',
        'Agent',
        'Legacy Duplicate',
        'Legacy Booking ID',
        'Method',
        'Amount',
        'Transaction Head ID',
        'Finance Journal Entry ID',
        'Payment Reference',
        'Reference / Description',
        'Bank Book Sync Key',
    ],
    $paymentAuditRows
);

csvWrite(
    $csvDir.'/05_Bank_Journal_Check.csv',
    [
        'Payment Row ID',
        'Booking No',
        'Payment Date',
        'Payment Amount',
        'Journal ID',
        'Journal No',
        'Journal Date',
        'Journal Status',
        'Line No',
        'Side',
        'Head ID',
        'Head',
        'Line Amount',
        'Memo',
    ],
    $journalRows
);

csvWrite(
    $csvDir.'/06_Exceptions.csv',
    [
        'Type',
        'Booking',
        'Reference',
        'Amount',
        'Details',
    ],
    $exceptions
);

if ($rawLegacyHeaders) {
    csvWrite(
        $csvDir.'/07_Raw_Legacy_Month.csv',
        $rawLegacyHeaders,
        $rawLegacyRows
    );
}

/*
|--------------------------------------------------------------------------
| Workbook builder
|--------------------------------------------------------------------------
|
| Use Python/openpyxl only for presentation.
| All financial extraction above is Laravel/PHP read-only.
|
*/

$manifest = [
    'month' => $month,
    'generated_at' => date(DATE_ATOM),
    'legacy_number_column' => $legacyNumberCol,
    'legacy_date_column' => $legacyDateCol,
    'legacy_total_column' => $legacyTotalCol,
    'legacy_paid_column' => $legacyPaidCol,
    'csv_dir' => $csvDir,
];

file_put_contents(
    $csvDir.'/manifest.json',
    json_encode(
        $manifest,
        JSON_PRETTY_PRINT
        | JSON_UNESCAPED_SLASHES
    )
);

echo $csvDir.PHP_EOL;
