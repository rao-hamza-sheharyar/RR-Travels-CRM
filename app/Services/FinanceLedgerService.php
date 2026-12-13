<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanceLedgerService
{
    public const TIMEZONE = 'Europe/London';

    // FINANCE_LEDGER_SCHEMA_CACHE_V71_20261009
    private array $ledgerTableCache = [];

    private array $ledgerColumnCache = [];

    private function ledgerHasTable(
        string $table
    ): bool {
        if (
            array_key_exists(
                $table,
                $this->ledgerTableCache
            )
        ) {
            return $this->ledgerTableCache[
                $table
            ];
        }

        return $this->ledgerTableCache[
            $table
        ] =
            Schema::hasTable(
                $table
            );
    }

    private function ledgerHasColumn(
        string $table,
        string $column
    ): bool {
        $key =
            $table.'.'.$column;

        if (
            array_key_exists(
                $key,
                $this->ledgerColumnCache
            )
        ) {
            return $this->ledgerColumnCache[
                $key
            ];
        }

        if (
            ! $this->ledgerHasTable(
                $table
            )
        ) {
            return $this->ledgerColumnCache[
                $key
            ] = false;
        }

        return $this->ledgerColumnCache[
            $key
        ] =
            Schema::hasColumn(
                $table,
                $column
            );
    }

    // FINANCE_LEDGER_AVAILABILITY_CACHE_V1_20261008
    // FINANCE_LEDGER_BULK_AVAILABILITY_V6_FIXED_20261008
    private ?bool $availabilityCache = null;

    public function available(): bool
    {
        if ($this->availabilityCache !== null) {
            return $this->availabilityCache;
        }

        $required = [
            'finance_suppliers',
            'finance_supplier_transactions',
            'finance_expenses',
        ];

        // FINANCE_LEDGER_SQLITE_COMPAT_V71_20261009
        if (DB::getDriverName() !== 'mysql') {
            foreach ($required as $table) {
                if (! $this->ledgerHasTable($table)) {
                    return $this->availabilityCache = false;
                }
            }

            return $this->availabilityCache = true;
        }


        $placeholders =
            implode(
                ',',
                array_fill(
                    0,
                    count($required),
                    '?'
                )
            );

        $rows =
            DB::select(
                "SELECT DISTINCT "
                ."TABLE_NAME AS tbl "
                ."FROM information_schema.TABLES "
                ."WHERE TABLE_SCHEMA = DATABASE() "
                ."AND TABLE_NAME IN ({$placeholders}) "
                ."AND TABLE_TYPE IN "
                ."('BASE TABLE', 'SYSTEM VERSIONED')",
                $required
            );

        $existing =
            array_map(
                fn (object $row): string =>
                    (string) $row->tbl,
                $rows
            );

        return $this->availabilityCache =
            count(
                array_intersect(
                    $required,
                    $existing
                )
            )
            ===
            count($required);
    }

    public function summary(string $from, string $to): array
    {
        $bookings = $this->bookingsBetween($from, $to);
        $sales = (float) $bookings->sum(fn (object $booking): float => $this->bookingSale($booking));
        // Avoid one supplier-payable query for every booking.
        // Chunk IDs to keep SQL parameter counts bounded.
        $manualRowsByBooking = collect();

        if (
            $bookings->isNotEmpty()
            && Schema::hasTable('booking_supplier_payables')
        ) {
            $bookingIds = $bookings
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->unique();

            foreach ($bookingIds->chunk(400) as $ids) {
                $batch = DB::table('booking_supplier_payables')
                    ->whereIn('booking_id', $ids->all())
                    ->get([
                        'booking_id',
                        'service_type',
                        'payable_amount',
                    ]);

                foreach ($batch as $row) {
                    $key = (int) $row->booking_id;

                    if (!$manualRowsByBooking->has($key)) {
                        $manualRowsByBooking->put($key, collect());
                    }

                    $manualRowsByBooking->get($key)->push($row);
                }
            }
        }

        $costOfSales = (float) $bookings->sum(
            fn (object $booking): float => $this->bookingCost(
                $booking,
                $manualRowsByBooking->get(
                    (int) ($booking->id ?? 0),
                    collect()
                )
            )
        );
        $grossProfit = $sales - $costOfSales;
        $expenses = $this->approvedExpensesTotal($from, $to);
        $supplierPaid = $this->approvedSupplierPaymentsTotal($from, $to);
        $receipts = $this->customerReceiptsTotal($from, $to);
        $supplierBalances = $this->supplierBalances();

        return [
            'from' => $from,
            'to' => $to,
            'reporting_timezone' => self::TIMEZONE,
            'currency' => 'GBP',
            'customer_receipts' => round($receipts, 2),
            'sales_booked' => round($sales, 2),
            'cost_of_sales' => round($costOfSales, 2),
            'gross_profit' => round($grossProfit, 2),
            'approved_expenses' => round($expenses, 2),
            'net_profit' => round($grossProfit - $expenses, 2),
            'supplier_payments' => round($supplierPaid, 2),
            'supplier_outstanding' => round((float) $supplierBalances->sum('outstanding'), 2),
            'supplier_credit_balance' => round((float) $supplierBalances->sum('credit_balance'), 2),
            'pending_supplier_payments' => $this->pendingSupplierPaymentCount(),
            'pending_expenses' => $this->pendingExpenseCount(),
            'bookings_count' => $bookings->count(),
            'unreconciled_bookings_count' => $this->unreconciledBookingsCount(),
            // Profit figures remain numeric for existing callers.
            // Their accounting basis may require supplier reconciliation.
            'profit_reporting_status' => 'provisional',
            'profit_reporting_notice' =>
                'Gross and net profit are provisional estimates. ' .
                'Review supplier payable allocations and booking-level ' .
                'cost reconciliation before treating totals as final.',
            'accuracy' => [
                'ledger_available' => $this->available(),
                'customer_receipts_source' => $this->ledgerHasTable('booking_payment_rows') ? 'booking_payment_rows' : 'payments',
                'sales_basis' => 'Booking total_amount, then sale_price, then passenger_total.',
                'cost_basis' => 'Recorded booking costs and supplier payables, subject to allocation reconciliation.',
                'supplier_due_basis' => 'Recorded supplier payable plus opening balance less approved supplier payments, plus refunds.',
                'expense_basis' => 'Approved finance expense entries only.',
                'message' => 'Ledger active. Profit figures are provisional until supplier allocations and cost reconciliation are verified.',
            ],
        ];
    }

    public function supplierBalances(): Collection
    {
        $suppliers = $this->available()
            ? DB::table('finance_suppliers')->orderBy('name')->get()->keyBy(fn (object $row): string => $this->normalName($row->name))
            : collect();

        // BOOKING_SUPPLIER_LEDGER_ALLOCATION_V1
        $activeBookings = $this->activeBookings();
        $bookingById = $activeBookings->keyBy('id');

        $bookingGroups = app(BookingSupplierPayableService::class)
            ->forBookings($activeBookings)
            ->groupBy(
                fn (array $line): string =>
                    $this->normalName($line['supplier_name'])
            );

        $transactionGroups = $this->available()
            ? DB::table('finance_supplier_transactions as transactions')
                ->join('finance_suppliers as suppliers', 'suppliers.id', '=', 'transactions.supplier_id')
                ->where('transactions.status', 'approved')
                ->select('transactions.*', 'suppliers.name as supplier_name')
                ->get()
                ->groupBy(fn (object $row): string => $this->normalName($row->supplier_name))
            : collect();

        $keys = $suppliers->keys()->merge($bookingGroups->keys())->merge($transactionGroups->keys())->unique()->sort()->values();

        return $keys->map(function (string $key) use ($suppliers, $bookingGroups, $transactionGroups, $bookingById): array {
            $supplier = $suppliers->get($key);
            $bookings = $bookingGroups->get($key, collect());
            $transactions = $transactionGroups->get($key, collect());
            $firstAllocation = $bookings->first();

            $name = (string) (
                $supplier->name
                ?? ($firstAllocation['supplier_name'] ?? null)
                ?? $transactions->first()?->supplier_name
                ?? $key
            );

            $payable = (float) $bookings->sum(
                fn (array $line): float =>
                    (float) ($line['payable'] ?? 0)
            );

            $ticketCost = (float) $bookings
                ->filter(
                    fn (array $line): bool =>
                        $line['service_type'] === 'flight'
                )
                ->sum(
                    fn (array $line): float =>
                        (float) (
                            $bookingById->get(
                                (int) $line['booking_id']
                            )->ticket_cost ?? 0
                        )
                );
            $payments = (float) $transactions
                ->where('entry_type', 'payment')
                ->sum(fn (object $row): float => (float) $row->amount);
            $refunds = (float) $transactions
                ->where('entry_type', 'refund')
                ->sum(fn (object $row): float => (float) $row->amount);
            $opening = (float) ($supplier->opening_balance ?? 0);
            $netPaid = $payments - $refunds;
            $rawBalance = $opening + $payable - $netPaid;

            return [
                'supplier_id' => $supplier?->id ? (int) $supplier->id : null,
                'name' => $name,
                'status' => $supplier->status ?? 'discovered',
                'currency' => $supplier->currency ?? 'GBP',
                'account_reference' => $supplier->account_reference ?? null,
                'bookings_count' => $bookings->pluck('booking_id')->unique()->count(),
                'recorded_ticket_cost' => round($ticketCost, 2),
                'recorded_supplier_payable' => round($payable, 2),
                'opening_balance' => round($opening, 2),
                'approved_payments' => round($payments, 2),
                'approved_refunds' => round($refunds, 2),
                'net_paid' => round($netPaid, 2),
                'outstanding' => round(max(0, $rawBalance), 2),
                'credit_balance' => round(max(0, -$rawBalance), 2),
            ];
        })->values();
    }

    public function recentLedger(string $from, string $to, int $limit = 250): Collection
    {
        $supplierRows = $this->available()
            ? DB::table('finance_supplier_transactions as transactions')
                ->join('finance_suppliers as suppliers', 'suppliers.id', '=', 'transactions.supplier_id')
                ->leftJoin('users as creators', 'creators.id', '=', 'transactions.created_by')
                ->leftJoin('users as approvers', 'approvers.id', '=', 'transactions.approved_by')
                ->whereBetween('transactions.transaction_date', [$from, $to])
                ->select(
                    'transactions.*',
                    'suppliers.name as supplier_name',
                    'creators.name as created_by_name',
                    'approvers.name as approved_by_name',
                )
                ->get()
                ->map(fn (object $row): array => [
                    'kind' => 'supplier',
                    'id' => (int) $row->id,
                    'date' => $row->transaction_date,
                    'category' => $row->entry_type === 'refund' ? 'Supplier refund' : 'Supplier payment',
                    'party' => $row->supplier_name,
                    'description' => $row->notes ?: ($row->entry_type === 'refund' ? 'Supplier refund' : 'Supplier payment'),
                    'amount' => (float) $row->amount,
                    'payment_method' => $row->payment_method,
                    'reference' => $row->reference,
                    'booking_id' => $row->booking_id ? (int) $row->booking_id : null,
                    'status' => $row->status,
                    'created_by_name' => $row->created_by_name,
                    'approved_by_name' => $row->approved_by_name,
                    'created_at' => $row->created_at,
                ])
            : collect();

        $expenseRows = $this->available()
            ? DB::table('finance_expenses as expenses')
                ->leftJoin('finance_suppliers as suppliers', 'suppliers.id', '=', 'expenses.supplier_id')
                ->leftJoin('users as creators', 'creators.id', '=', 'expenses.created_by')
                ->leftJoin('users as approvers', 'approvers.id', '=', 'expenses.approved_by')
                ->whereBetween('expenses.expense_date', [$from, $to])
                ->select(
                    'expenses.*',
                    'suppliers.name as supplier_name',
                    'creators.name as created_by_name',
                    'approvers.name as approved_by_name',
                )
                ->get()
                ->map(fn (object $row): array => [
                    'kind' => 'expense',
                    'id' => (int) $row->id,
                    'date' => $row->expense_date,
                    'category' => $row->category,
                    'party' => $row->supplier_name,
                    'description' => $row->description,
                    'amount' => (float) $row->amount,
                    'payment_method' => $row->payment_method,
                    'reference' => $row->reference,
                    'booking_id' => $row->booking_id ? (int) $row->booking_id : null,
                    'status' => $row->status,
                    'created_by_name' => $row->created_by_name,
                    'approved_by_name' => $row->approved_by_name,
                    'created_at' => $row->created_at,
                ])
            : collect();

        return $supplierRows
            ->concat($expenseRows)
            ->sortByDesc(fn (array $row): string => ($row['date'] ?? '').' '.($row['created_at'] ?? ''))
            ->take($limit)
            ->values();
    }

    public function customerReceiptRows(string $from, string $to): Collection
    {
        if ($this->ledgerHasTable('booking_payment_rows')) {
            return DB::table('booking_payment_rows as payments')
                ->leftJoin('bookings', 'bookings.id', '=', 'payments.booking_id')
                // FINANCE_LEDGER_LEGACY_RECEIPT_ROWS_V1_20261007
                ->where(
                    function ($booking): void {
                        $booking
                            ->whereNull(
                                'bookings.booking_no'
                            )
                            ->orWhere(
                                'bookings.booking_no',
                                'not like',
                                'LEGACY-%'
                            );
                    }
                )
                ->whereBetween('payments.payment_date', [$from, $to])
                ->orderByDesc('payments.payment_date')
                ->orderByDesc('payments.id')
                ->select(
                    'payments.id',
                    'payments.booking_id',
                    'bookings.booking_no',
                    'bookings.customer_name',
                    'bookings.status as booking_status',
                    'payments.payment_date',
                    'payments.method',
                    'payments.amount',
                    'payments.payment_reference',
                )
                ->get();
        }

        if ($this->ledgerHasTable('payments')) {
            return DB::table('payments')
                ->whereBetween('payment_date', [$from, $to])
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->get();
        }

        return collect();
    }

    // FINANCE_SUPPLIER_DUE_BATCH_V1_20261008
    public function bookingSupplierDueMap(
        Collection $bookings
    ): array {
        $bookings =
            $bookings
                ->filter(
                    fn ($booking): bool =>
                        isset($booking->id)
                )
                ->values();

        if ($bookings->isEmpty()) {
            return [];
        }

        if (! $this->available()) {
            return $bookings
                ->mapWithKeys(
                    fn (object $booking): array => [
                        (int) $booking->id =>
                            null,
                    ]
                )
                ->all();
        }

        $suppliers =
            DB::table(
                'finance_suppliers'
            )
                ->orderBy('id')
                ->get([
                    'id',
                    'name',
                ])
                ->groupBy(
                    fn (object $supplier): string =>
                        strtolower(
                            (string) $supplier->name
                        )
                )
                ->map(
                    fn ($group) =>
                        $group->first()
                );

        $bookingIds =
            $bookings
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->values();

        $supplierIds =
            $suppliers
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->values();

        $transactionsByBooking =
            collect();

        if (
            $bookingIds->isNotEmpty()
            && $supplierIds->isNotEmpty()
        ) {
            $transactionsByBooking =
                DB::table(
                    'finance_supplier_transactions'
                )
                    ->whereIn(
                        'booking_id',
                        $bookingIds
                    )
                    ->whereIn(
                        'supplier_id',
                        $supplierIds
                    )
                    ->where(
                        'status',
                        'approved'
                    )
                    ->get([
                        'booking_id',
                        'supplier_id',
                        'entry_type',
                        'amount',
                    ])
                    ->groupBy(
                        fn (object $row): int =>
                            (int) $row->booking_id
                    );
        }

        $result = [];

        foreach ($bookings as $booking) {
            $bookingId =
                (int) $booking->id;

            $supplierName =
                $this->bookingSupplierName(
                    $booking
                );

            $payable =
                $this->bookingSupplierPayable(
                    $booking
                );

            if (
                $supplierName === ''
                && $payable <= 0
            ) {
                $result[$bookingId] =
                    0.0;

                continue;
            }

            $supplier =
                $suppliers->get(
                    $this->normalName(
                        $supplierName
                    )
                );

            $paid = 0.0;

            if ($supplier) {
                $transactions =
                    $transactionsByBooking
                        ->get(
                            $bookingId,
                            collect()
                        )
                        ->where(
                            'supplier_id',
                            (int) $supplier->id
                        );

                $paid =
                    (float) $transactions
                        ->where(
                            'entry_type',
                            'payment'
                        )
                        ->sum('amount')
                    - (float) $transactions
                        ->where(
                            'entry_type',
                            'refund'
                        )
                        ->sum('amount');
            }

            $result[$bookingId] =
                round(
                    max(
                        0,
                        $payable - $paid
                    ),
                    2
                );
        }

        return $result;
    }

    public function bookingSupplierDue(object $booking): ?float
    {
        if (! $this->available()) {
            return null;
        }

        $lines = app(BookingSupplierPayableService::class)
            ->forBooking($booking);

        if ($lines->isEmpty()) {
            return 0.0;
        }

        // An unknown supplier payable must not appear as fully paid.
        if ($lines->contains(
            fn (array $line): bool => $line['payable'] === null
        )) {
            return null;
        }

        $payable = (float) $lines->sum(
            fn (array $line): float => (float) $line['payable']
        );

        $names = $lines->pluck('supplier_name')
            ->map(fn ($name): string => $this->normalName($name))
            ->unique()
            ->values()
            ->all();

        $transactions = DB::table('finance_supplier_transactions as t')
            ->join('finance_suppliers as s', 's.id', '=', 't.supplier_id')
            ->where('t.booking_id', $booking->id)
            ->where('t.status', 'approved')
            ->whereIn(DB::raw('LOWER(TRIM(s.name))'), $names)
            ->get(['t.entry_type', 't.amount']);

        $paid = (float) $transactions
            ->where('entry_type', 'payment')
            ->sum('amount');

        $refunded = (float) $transactions
            ->where('entry_type', 'refund')
            ->sum('amount');

        return round(max(0, $payable - $paid + $refunded), 2);
    }

    public function customerReceiptsTotal(string $from, string $to): float
    {
        if ($this->ledgerHasTable('booking_payment_rows')) {
            $query =
                DB::table('booking_payment_rows')
                    ->whereBetween(
                        'payment_date',
                        [
                            $from,
                            $to,
                        ]
                    );

            // FINANCE_LEDGER_LEGACY_RECEIPT_TOTAL_V1_20261007
            $this->excludeLegacyLinkedBooking(
                $query,
                'booking_payment_rows'
            );

            return (float)
                $query->sum('amount');
        }

        if ($this->ledgerHasTable('payments')) {
            $query =
                DB::table('payments')
                    ->whereBetween(
                        'payment_date',
                        [
                            $from,
                            $to,
                        ]
                    )
                    ->where(
                        'status',
                        'Paid'
                    );

            $this->excludeLegacyLinkedBooking(
                $query,
                'payments'
            );

            return (float)
                $query->sum('amount');
        }

        return 0.0;
    }

    public function approvedSupplierPaymentsTotal(string $from, string $to): float
    {
        if (! $this->available()) {
            return 0.0;
        }

        $payments = (float) DB::table('finance_supplier_transactions')
            ->where('status', 'approved')
            ->where('entry_type', 'payment')
            ->whereBetween('transaction_date', [$from, $to])
            ->sum('amount');
        $refunds = (float) DB::table('finance_supplier_transactions')
            ->where('status', 'approved')
            ->where('entry_type', 'refund')
            ->whereBetween('transaction_date', [$from, $to])
            ->sum('amount');

        return $payments - $refunds;
    }

    public function approvedExpensesTotal(string $from, string $to): float
    {
        return $this->available()
            ? (float) DB::table('finance_expenses')
                ->where('status', 'approved')
                ->whereBetween('expense_date', [$from, $to])
                ->sum('amount')
            : 0.0;
    }

    public function pendingSupplierPaymentCount(): int
    {
        return $this->available()
            ? DB::table('finance_supplier_transactions')->where('status', 'pending')->count()
            : 0;
    }

    public function pendingExpenseCount(): int
    {
        return $this->available()
            ? DB::table('finance_expenses')->where('status', 'pending')->count()
            : 0;
    }

    // FINANCE_LEDGER_LEGACY_LINK_HELPER_V1_20261007
    private function excludeLegacyLinkedBooking(
        $query,
        string $table
    ) {
        if (
            ! $this->ledgerHasTable('bookings')
            || ! $this->ledgerHasColumn(
                'bookings',
                'booking_no'
            )
        ) {
            return $query;
        }

        if (
            $this->ledgerHasColumn(
                $table,
                'booking_id'
            )
        ) {
            $query->whereNotExists(
                function ($legacy) use ($table): void {
                    $legacy
                        ->selectRaw('1')
                        ->from(
                            'bookings as legacy_booking'
                        )
                        ->whereColumn(
                            'legacy_booking.id',
                            $table.'.booking_id'
                        )
                        ->where(
                            'legacy_booking.booking_no',
                            'like',
                            'LEGACY-%'
                        );
                }
            );

            return $query;
        }

        if (
            $this->ledgerHasColumn(
                $table,
                'booking_no'
            )
        ) {
            $query->where(
                function ($booking) use ($table): void {
                    $booking
                        ->whereNull(
                            $table.'.booking_no'
                        )
                        ->orWhere(
                            $table.'.booking_no',
                            'not like',
                            'LEGACY-%'
                        );
                }
            );
        }

        return $query;
    }


    private function bookingsBetween(string $from, string $to): Collection
    {
        if (! $this->ledgerHasTable('bookings')) {
            return collect();
        }

        $query = DB::table('bookings');
        if ($this->ledgerHasColumn('bookings', 'booking_date')) {
            $query->whereBetween('booking_date', [$from, $to]);
        } elseif ($this->ledgerHasColumn('bookings', 'created_at')) {
            $query->whereBetween(DB::raw('DATE(created_at)'), [$from, $to]);
        }

        return $this->excludeInactiveBookings($query)->get();
    }

    private function activeBookings(): Collection
    {
        if (! $this->ledgerHasTable('bookings')) {
            return collect();
        }

        return $this->excludeInactiveBookings(DB::table('bookings'))->get();
    }

    private function excludeInactiveBookings($query)
    {
        // FINANCE_LEDGER_LEGACY_BOOKING_ISOLATION_V1_20261007
        if (
            $this->ledgerHasColumn(
                'bookings',
                'booking_no'
            )
        ) {
            $query->where(
                'booking_no',
                'not like',
                'LEGACY-%'
            );
        }

        if ($this->ledgerHasColumn('bookings', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        if ($this->ledgerHasColumn('bookings', 'status')) {
            $query->whereNotIn(DB::raw('LOWER(COALESCE(status, ""))'), ['cancelled', 'canceled', 'draft', 'deleted', 'archived']);
        }

        return $query;
    }

    private function bookingSupplierName(?object $booking): string
    {
        if (! $booking) {
            return '';
        }

        foreach (['flight_supplier', 'visa_supplier', 'hotel_supplier', 'transport_supplier', 'supplier_name'] as $column) {
            if (filled($booking->{$column} ?? null)) {
                return trim((string) $booking->{$column});
            }
        }

        return '';
    }

    private function bookingSupplierPayable(object $booking): float
    {
        // VISA_SUPPLIER_PAYABLE_V1
        return
            max(
                0,
                (float) ($booking->supplier_payable ?? 0)
            )
            + max(
                0,
                (float) ($booking->visa_supplier_payable ?? 0)
            );
    }

    // BOOKING_FINANCE_PROFIT_PREVIEW_V1
    public function bookingProfitPreview(object $booking): array
    {
        $bookingId = (int) ($booking->id ?? 0);

        $services = array_values(array_unique(array_filter(
            array_map(
                static fn (string $value): string =>
                    trim(strtolower($value)),
                explode(',', (string) ($booking->services ?? ''))
            )
        )));

        $has = static fn (string $name): bool =>
            in_array($name, $services, true);

        $manual = Schema::hasTable('booking_supplier_payables')
            ? DB::table('booking_supplier_payables')
                ->where('booking_id', $bookingId)
                ->get(['service_type', 'payable_amount'])
            : collect();

        $manualCost = static function (string $service) use ($manual): float {
            return (float) $manual
                ->filter(
                    static fn ($row): bool =>
                        strtolower((string) $row->service_type)
                        === $service
                )
                ->sum('payable_amount');
        };

        $missing = [];

        $flightRecorded =
            $manualCost('flight') > 0
            || (float) ($booking->ticket_cost ?? 0) > 0
            || (float) ($booking->supplier_payable ?? 0) > 0
            || (float) ($booking->basic_cost ?? 0) > 0;

        $visaRecorded =
            $manualCost('visa') > 0
            || (float) ($booking->visa_supplier_payable ?? 0) > 0
            || (float) ($booking->visa_basic_cost ?? 0) > 0;

        if ($has('flight') && ! $flightRecorded) {
            $missing[] = 'Flight';
        }

        if ($has('visa') && ! $visaRecorded) {
            $missing[] = 'Visa';
        }

        if ($has('hotel') && $manualCost('hotel') <= 0) {
            $missing[] = 'Hotel';
        }

        if (
            ($has('transportation') || $has('transport'))
            && $manualCost('transport') <= 0
        ) {
            $missing[] = 'Transportation';
        }

        if ($has('others') && $manualCost('other') <= 0) {
            $missing[] = 'Others';
        }

        $additionalHotels = Schema::hasTable('booking_hotels')
            ? DB::table('booking_hotels')
                ->where('booking_id', $bookingId)
                ->get(['hotel_total_amount'])
            : collect();

        if (
            $has('hotel')
            && $additionalHotels->count() > 0
            && $manualCost('additional_hotel') <= 0
        ) {
            $missing[] = 'Additional Hotel';
        }

        $warnings = [];

        // Supplier cost classification must be reconciled
        // before presenting an estimated profit.
        $legacyFlightPayable = max(
            0,
            (float) ($booking->supplier_payable ?? 0)
        );

        $primaryFlightCost = collect([
            'ticket_cost',
            'basic_cost',
            'tax_cost',
            'apc_cost',
            'safi_cost',
        ])->sum(
            fn (string $column): float =>
                (float) ($booking->{$column} ?? 0)
        );

        $ancillaryFlightCost = collect([
            'additional_expenses',
            'bank_fee',
            'card_fee',
            'misc_fee',
        ])->sum(
            fn (string $column): float =>
                (float) ($booking->{$column} ?? 0)
        );

        $unreconciledSupplierAllocation =
            (
                $has('flight')
                && $legacyFlightPayable > 0
                && (
                    $manualCost('other') > 0
                    || (
                        count($services) === 1
                        && $manualCost('flight') > 0
                    )
                    || (
                        $primaryFlightCost <= 0
                        && $ancillaryFlightCost > 0
                    )
                )
            )
            || (
                count($services) === 1
                && $manualCost('other') > 0
                && !$has('other')
            );

        if ($unreconciledSupplierAllocation) {
            $warnings[] =
                'Flight supplier allocations require cost reconciliation. ' .
                'Verify additional suppliers, service types and ' .
                'possible duplicate payables.';
        }

        if (
            $has('hotel')
            && (float) ($booking->hotel_total_amount ?? 0) > 0
        ) {
            $componentTotal = round(
                (float) ($booking->hotel_room_charges ?? 0)
                + (float) ($booking->hotel_tax ?? 0)
                + (float) ($booking->hotel_service_charge ?? 0)
                + (float) ($booking->hotel_other_charges ?? 0),
                2
            );

            $hotelTotal = round(
                (float) $booking->hotel_total_amount,
                2
            );

            if (
                $componentTotal > 0
                && abs($hotelTotal - $componentTotal) > 0.009
            ) {
                $warnings[] = 'Hotel selling breakdown differs from Hotel Total';
            }
        }

        if (count($services) >= 2) {
            $passengers = DB::table('booking_passengers')
                ->where('booking_id', $bookingId)
                ->get([
                    'flight_amount',
                    'hotel_amount',
                    'cab_amount',
                    'fee_amount',
                    'total_amount',
                ]);

            $hasCustomerPayments =
                (float) ($booking->paid_amount ?? 0) > 0
                || DB::table('booking_payment_rows')
                    ->where('booking_id', $bookingId)
                    ->exists();

            $pricing = app(
                BookingServicePriceCalculator::class
            )->analyze(
                $booking,
                $passengers,
                $additionalHotels,
                $hasCustomerPayments
            );

            foreach ($pricing['warnings'] as $warning) {
                $warnings[] = $warning;
            }
        }

        $approvedExpenses = 0.0;

        if (
            Schema::hasTable('finance_expenses')
            && Schema::hasColumn('finance_expenses', 'booking_id')
            && Schema::hasColumn('finance_expenses', 'status')
        ) {
            $approvedExpenses = (float) DB::table('finance_expenses')
                ->where('booking_id', $bookingId)
                ->where('status', 'approved')
                ->sum('amount');
        }

        $selling = round($this->bookingSale($booking), 2);
        $cost = round($this->bookingCost($booking), 2);
        $approvedExpenses = round($approvedExpenses, 2);

        $provisional = round(
            $selling - $cost - $approvedExpenses,
            2
        );

        $ready = $missing === [] && $warnings === [];

        return [
            'selling_total' => $selling,
            'recorded_supplier_cost' => $unreconciledSupplierAllocation ? null : $cost,
            'approved_booking_expenses' => $approvedExpenses,
            'provisional_margin' => $unreconciledSupplierAllocation ? null : $provisional,
            'net_profit_estimate' => $ready ? $provisional : null,
            'status' => $ready
                ? 'ready_for_finance_review'
                : 'pending_reconciliation',
            'missing_cost_services' => array_values(array_unique($missing)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    private function bookingSale(object $booking): float
    {
        // MULTI_SERVICE_LEDGER_SALE_V1
        $services = array_values(array_filter(
            array_map(
                static fn (string $value): string =>
                    trim(strtolower($value)),
                explode(',', (string) ($booking->services ?? ''))
            )
        ));

        $bookingId = (int) ($booking->id ?? 0);

        if (count($services) >= 2 && $bookingId > 0) {
            $passengers = DB::table('booking_passengers')
                ->where('booking_id', $bookingId)
                ->get([
                    'flight_amount',
                    'hotel_amount',
                    'cab_amount',
                    'fee_amount',
                    'total_amount',
                ]);

            $hotels = Schema::hasTable('booking_hotels')
                ? DB::table('booking_hotels')
                    ->where('booking_id', $bookingId)
                    ->get(['hotel_total_amount'])
                : collect();

            $hasPayments =
                (float) ($booking->paid_amount ?? 0) > 0
                || DB::table('booking_payment_rows')
                    ->where('booking_id', $bookingId)
                    ->exists();

            return (float) app(
                BookingServicePriceCalculator::class
            )->analyze(
                $booking,
                $passengers,
                $hotels,
                $hasPayments
            )['total'];
        }

        foreach (['total_amount', 'sale_price', 'passenger_total'] as $column) {
            $value = (float) ($booking->{$column} ?? 0);
            if ($value > 0) {
                return $value;
            }
        }

        return 0.0;
    }

    private function bookingCost(
        object $booking,
        ?\Illuminate\Support\Collection $prefetchedManualRows = null
    ): float
    {
        // VISA_PROFIT_CALC_UNIVERSAL_V1_20261006
        // Flight and Visa are independent services. Resolve each
        // service cost once and then combine them, preventing both
        // missing Visa cost and double counting its breakdown.
        $ticketCost =
            (float) ($booking->ticket_cost ?? 0);

        $flightComponents = collect([
            'basic_cost',
            'tax_cost',
            'apc_cost',
            'safi_cost',
            'additional_expenses',
            'bank_fee',
            'card_fee',
            'misc_fee',
        ])->sum(
            fn (string $column): float =>
                (float) ($booking->{$column} ?? 0)
        );

        // Primary ticket costs are distinct from ancillary fees.
        // A fee alone must not suppress a recorded supplier payable.
        $flightPrimaryComponents = collect([
            'basic_cost',
            'tax_cost',
            'apc_cost',
            'safi_cost',
        ])->sum(
            fn (string $column): float =>
                (float) ($booking->{$column} ?? 0)
        );

        $flightSupplierPayable =
            (float) ($booking->supplier_payable ?? 0);

        if ($ticketCost > 0) {
            $flightCost = $ticketCost;
        } elseif ($flightPrimaryComponents > 0) {
            $flightCost = (float) $flightComponents;
        } elseif ($flightSupplierPayable > 0) {
            $flightCost = $flightSupplierPayable;
        } else {
            $flightCost = (float) $flightComponents;
        }

        $visaSupplierPayable =
            (float) (
                $booking->visa_supplier_payable
                ?? 0
            );

        $visaComponents = collect([
            'visa_basic_cost',
            'visa_tax_cost',
            'visa_apc_cost',
            'visa_safi_cost',
        ])->sum(
            fn (string $column): float =>
                (float) ($booking->{$column} ?? 0)
        );

        $visaCost =
            $visaSupplierPayable > 0
                ? $visaSupplierPayable
                : (float) $visaComponents;

        // MULTI_SERVICE_MANUAL_FINANCE_COST_V1
        // Finance-entered payable overrides replace matching
        // legacy costs. They are never added twice.
        $extraServiceCost = 0.0;

        $multiServiceBooking = str_contains(
            (string) ($booking->services ?? ''),
            ','
        );

        if (
            (int) ($booking->id ?? 0) > 0
            && (
                $prefetchedManualRows !== null
                || Schema::hasTable('booking_supplier_payables')
            )
        ) {
            $manualRows = $prefetchedManualRows
                ?? DB::table('booking_supplier_payables')
                    ->where('booking_id', $booking->id)
                    ->get(['service_type', 'payable_amount']);

            $costs = [];

            foreach ($manualRows as $row) {
                $service = strtolower(
                    trim((string) $row->service_type)
                );

                $costs[$service] =
                    ($costs[$service] ?? 0)
                    + max(0, (float) $row->payable_amount);
            }

            // Preserve existing multi-service override behavior.
            // For single-service legacy payables, do not assume that
            // a manual supplier is the same liability.
            if (
                array_key_exists('flight', $costs)
                && (
                    $multiServiceBooking
                    || $flightSupplierPayable <= 0
                )
            ) {
                $flightCost = $costs['flight'];
            }

            if (
                array_key_exists('visa', $costs)
                && (
                    $multiServiceBooking
                    || $visaSupplierPayable <= 0
                )
            ) {
                $visaCost = $costs['visa'];
            }

            foreach ([
                'hotel',
                'transport',
                'additional_hotel',
                'other',
            ] as $service) {
                if (!$multiServiceBooking) {
                    $booked = array_values(array_filter(
                        array_map(
                            static fn (string $value): string =>
                                trim(strtolower($value)),
                            explode(
                                ',',
                                (string) ($booking->services ?? '')
                            )
                        )
                    ));

                    $isBooked = in_array(
                        $service,
                        $booked,
                        true
                    ) || (
                        $service === 'additional_hotel'
                        && in_array('hotel', $booked, true)
                    );

                    if (!$isBooked) {
                        // Keep unclassified supplier liabilities in
                        // their ledger, but never silently add them
                        // to a different single-service P/L.
                        continue;
                    }
                }

                $extraServiceCost += $costs[$service] ?? 0;
            }
        }

        return round(
            max(0, $flightCost)
            + max(0, $visaCost)
            + $extraServiceCost,
            2
        );
    }

    private function normalName(?string $name): string
    {
        return strtolower(trim((string) $name));
    }

    private function unreconciledBookingsCount(): int
    {
        if (! $this->ledgerHasTable('bookings')) {
            return 0;
        }

        $bookings =
            $this->excludeInactiveBookings(
                DB::table('bookings')
            )->get();
        $paymentSums = $this->ledgerHasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')->selectRaw('booking_id, SUM(COALESCE(amount, 0)) as total')->groupBy('booking_id')->pluck('total', 'booking_id')
            : collect();
        $receipts = $this->ledgerHasTable('booking_receipts')
            ? DB::table('booking_receipts')->orderByDesc('id')->get()->unique('booking_id')->keyBy('booking_id')
            : collect();

        return $bookings->filter(function (object $booking) use ($paymentSums, $receipts): bool {
            $bookingId = (int) $booking->id;
            $hasPaymentRows = $paymentSums->has($bookingId);
            $receipt = $receipts->get($bookingId);
            $resolvedPaid = $hasPaymentRows
                ? (float) $paymentSums->get($bookingId)
                : (float) ($receipt?->paid_amount ?? $booking->paid_amount ?? 0);
            $bookingPaid = (float) ($booking->paid_amount ?? 0);
            $total = (float) ($booking->total_amount ?? $booking->sale_price ?? $receipt?->total_amount ?? 0);
            $calculatedBalance = max(0, $total - $resolvedPaid);

            return ($hasPaymentRows && abs($bookingPaid - $resolvedPaid) > 0.01)
                || ($receipt && abs((float) ($receipt->paid_amount ?? 0) - $resolvedPaid) > 0.01)
                || ($receipt && abs((float) ($receipt->balance_amount ?? 0) - $calculatedBalance) > 0.01)
                || ($resolvedPaid > $total && $total >= 0);
        })->count();
    }
}
