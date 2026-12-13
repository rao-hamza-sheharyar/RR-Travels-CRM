<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanceDashboardService
{
    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    // FINANCE_DASHBOARD_QUERY_BATCH_V71_20261009
    private array $dashboardTableCache = [];

    private array $dashboardColumnCache = [];

    private function dashboardHasTable(
        string $table
    ): bool {
        if (
            array_key_exists(
                $table,
                $this->dashboardTableCache
            )
        ) {
            return $this->dashboardTableCache[
                $table
            ];
        }

        return $this->dashboardTableCache[
            $table
        ] =
            Schema::hasTable(
                $table
            );
    }

    private function dashboardHasColumn(
        string $table,
        string $column
    ): bool {
        $key =
            $table.'.'.$column;

        if (
            array_key_exists(
                $key,
                $this->dashboardColumnCache
            )
        ) {
            return $this->dashboardColumnCache[
                $key
            ];
        }

        if (
            ! $this->dashboardHasTable(
                $table
            )
        ) {
            return $this->dashboardColumnCache[
                $key
            ] = false;
        }

        return $this->dashboardColumnCache[
            $key
        ] =
            Schema::hasColumn(
                $table,
                $column
            );
    }

    public function stats(): array
    {
        $today = now(FinanceLedgerService::TIMEZONE)->toDateString();

        $receiptSnapshot =
            $this->receiptSnapshot(
                $today
            );

        $receivedToday =
            $receiptSnapshot[
                'amount_received_today'
            ];

        $ledgerSummary =
            $this->ledger->available()
                ? $this->ledger->summary(
                    $today,
                    $today
                )
                : null;

        $transactionMoney = $this->recordedTransactionMoney();

        return [
            'reporting_date' => $today,
            'recorded_receipts_gross' => $transactionMoney['gross'],
            'approved_customer_refunds' => $transactionMoney['refunds'],
            'recorded_receipts_net' => $transactionMoney['net'],
            'reporting_timezone' => FinanceLedgerService::TIMEZONE,
            'today_customer_receipts' => $receiptSnapshot['today_customer_receipts'],
            'amount_received_today' => $receivedToday,
            'bank_total' => $receiptSnapshot['bank_total'],
            'card_total' => $receiptSnapshot['card_total'],
            'cash_total' => $receiptSnapshot['cash_total'],
            'stripe_total' => $receiptSnapshot['stripe_total'],
            'other_total' => $receiptSnapshot['other_total'],
            'receipt_balance_total' => $this->receiptBalanceTotal(),
            'recorded_supplier_payable' => $this->recordedSupplierPayable(),
            'pending_finance_tasks_count' => $this->pendingFinanceTasksCount(),
            'unreconciled_bookings_count' => $ledgerSummary['unreconciled_bookings_count'] ?? $this->unreconciledBookingsCount(),
            'supplier_payments_today' => $ledgerSummary['supplier_payments'] ?? null,
            'expenses_today' => $ledgerSummary['approved_expenses'] ?? null,
            'sales_today' => $ledgerSummary['sales_booked'] ?? null,
            'cost_of_sales_today' => $ledgerSummary['cost_of_sales'] ?? null,
            'gross_profit_today' => $ledgerSummary['gross_profit'] ?? null,
            'profit_today' => $ledgerSummary['net_profit'] ?? null,
            'supplier_outstanding' => $ledgerSummary['supplier_outstanding'] ?? null,
            'pending_supplier_payments' => $ledgerSummary['pending_supplier_payments'] ?? null,
            'pending_expenses' => $ledgerSummary['pending_expenses'] ?? null,
            'data_quality' => $ledgerSummary
                ? [
                    'customer_receipts_source' =>
                        $this->dashboardHasTable(
                            'booking_payment_rows'
                        )
                            ? 'booking_payment_rows'
                            : 'paid payments fallback',

                    'customer_receipts_definition' =>
                        $this->dashboardHasTable(
                            'booking_payment_rows'
                        )
                            ? 'Positive recorded booking payment rows'
                            : 'Positive payment rows with Paid status',

                    'customer_receipts_approval_field_available' =>
                        ! $this->dashboardHasTable(
                            'booking_payment_rows'
                        )
                        && $this->dashboardHasColumn(
                            'payments',
                            'status'
                        ),
                    'supplier_payment_tracking_available' => true,
                    'expense_ledger_available' => true,
                    'profit_available' => true,
                    'approval_required' => true,
                    'message' =>
                        'Customer receipt totals use positive recorded payment rows. Supplier payments, expenses and profit use approved finance-ledger entries only.',
                ]
                : [
                    'customer_receipts_source' => $this->dashboardHasTable('booking_payment_rows')
                        ? 'booking_payment_rows'
                        : ($this->dashboardHasTable('payments') ? 'payments fallback' : 'not available'),
                    'supplier_payment_tracking_available' => false,
                    'expense_ledger_available' => false,
                    'profit_available' => false,
                    'approval_required' => true,
                    'message' => 'Finance ledger migration has not been applied yet. Supplier payments and profit are not calculated.',
                ],
        ];
    }

    private function receiptSnapshot(
        string $date
    ): array {
        $query =
            $this->recordedReceiptQuery(
                $date
            );

        if (! $query) {
            return [
                'today_customer_receipts' => 0,
                'amount_received_today' => 0.0,
                'bank_total' => 0.0,
                'card_total' => 0.0,
                'cash_total' => 0.0,
                'stripe_total' => 0.0,
                'other_total' => 0.0,
            ];
        }

        $rows =
            $query
                ->selectRaw(
                    "LOWER(TRIM(COALESCE(method, ''))) AS method_key"
                )
                ->selectRaw(
                    'COUNT(*) AS row_count'
                )
                ->selectRaw(
                    'SUM(COALESCE(amount, 0)) AS total_amount'
                )
                ->groupByRaw(
                    "LOWER(TRIM(COALESCE(method, '')))"
                )
                ->get();

        $cardMethods = [
            'card',
            'credit card',
            'debit card',
            'american express',
            'card machine',
            'square',
        ];

        $knownMethods = [
            'cash',
            'bank transfer',
            'bank',
            'card',
            'credit card',
            'debit card',
            'american express',
            'card machine',
            'stripe',
            'square',
        ];

        return [
            'today_customer_receipts' =>
                (int) $rows->sum(
                    'row_count'
                ),

            'amount_received_today' =>
                (float) $rows->sum(
                    'total_amount'
                ),

            'bank_total' =>
                (float) $rows
                    ->whereIn(
                        'method_key',
                        [
                            'bank transfer',
                            'bank',
                        ]
                    )
                    ->sum(
                        'total_amount'
                    ),

            'card_total' =>
                (float) $rows
                    ->whereIn(
                        'method_key',
                        $cardMethods
                    )
                    ->sum(
                        'total_amount'
                    ),

            'cash_total' =>
                (float) $rows
                    ->where(
                        'method_key',
                        'cash'
                    )
                    ->sum(
                        'total_amount'
                    ),

            'stripe_total' =>
                (float) $rows
                    ->where(
                        'method_key',
                        'stripe'
                    )
                    ->sum(
                        'total_amount'
                    ),

            'other_total' =>
                (float) $rows
                    ->reject(
                        fn ($row): bool =>
                            in_array(
                                (string) $row->method_key,
                                $knownMethods,
                                true
                            )
                    )
                    ->sum(
                        'total_amount'
                    ),
        ];
    }

    // FINANCE_RECORDED_RECEIPTS_V3
    public function customerReceipts(
        string $date
    ): float {
        $query = $this
            ->recordedReceiptQuery($date);

        return $query
            ? (float) $query->sum('amount')
            : 0.0;
    }

    public function paymentMethodTotal(
        string $method,
        string $date
    ): float {
        $query = $this
            ->recordedReceiptQuery($date);

        if (! $query) {
            return 0.0;
        }

        return (float) $query
            ->whereRaw(
                "LOWER(TRIM("
                ."COALESCE(method, '')"
                .")) = ?",
                [
                    strtolower(
                        trim($method)
                    ),
                ]
            )
            ->sum('amount');
    }

    public function cardTotal(
        string $date
    ): float {
        $query = $this
            ->recordedReceiptQuery($date);

        if (! $query) {
            return 0.0;
        }

        return (float) $query
            ->whereIn(
                DB::raw(
                    "LOWER(TRIM("
                    ."COALESCE(method, '')"
                    ."))"
                ),
                [
                    'card',
                    'credit card',
                    'debit card',
                    'american express',
                    'card machine',
                    'square',
                ]
            )
            ->sum('amount');
    }

    public function otherPaymentTotal(
        string $date
    ): float {
        $query = $this
            ->recordedReceiptQuery($date);

        if (! $query) {
            return 0.0;
        }

        return (float) $query
            ->whereNotIn(
                DB::raw(
                    "LOWER(TRIM("
                    ."COALESCE(method, '')"
                    ."))"
                ),
                [
                    'cash',
                    'bank transfer',
                    'bank',
                    'card',
                    'credit card',
                    'debit card',
                    'american express',
                    'card machine',
                    'stripe',
                    'square',
                ]
            )
            ->sum('amount');
    }


    /**
     * booking_payment_rows has no approval
     * column. These are therefore described as
     * positive recorded receipt rows.
     *
     * The legacy payments fallback is restricted
     * to Paid records.
     */
    private function recordedReceiptQuery(
        string $date
    ) {
        $table = $this->dashboardHasTable(
            'booking_payment_rows'
        )
            ? 'booking_payment_rows'
            : (
                $this->dashboardHasTable('payments')
                    ? 'payments'
                    : null
            );

        if (! $table) {
            return null;
        }

        $query = DB::table($table)
            ->whereDate(
                'payment_date',
                $date
            )
            ->where(
                'amount',
                '>',
                0
            );

        // FINANCE_DASHBOARD_LEGACY_RECEIPT_ISOLATION_V1_20261007
        $this->excludeLegacyLinkedBooking(
            $query,
            $table
        );

        if (
            $table === 'payments'
            && $this->dashboardHasColumn(
                'payments',
                'status'
            )
        ) {
            $query->whereRaw(
                "LOWER(TRIM("
                ."COALESCE(status, '')"
                .")) = ?",
                ['paid']
            );
        }

        return $query;
    }

    // FIN_TRANSACTION_MONEY_V1
    // Same recorded transaction basis as Finance Transactions summary.
    // These figures are NOT bank account balances.
    private function recordedTransactionMoney(): array
    {
        $empty = [
            'gross' => null,
            'refunds' => null,
            'net' => null,
        ];

        $requirements = [
            'bookings' => ['id'],
            'booking_payment_rows' => ['booking_id', 'amount'],
            'finance_booking_transactions' => [
                'booking_id', 'entry_type',
                'status', 'direction', 'amount'
            ],
        ];

        foreach ($requirements as $table => $columns) {
            if (! $this->dashboardHasTable($table)) {
                return $empty;
            }
            foreach ($columns as $column) {
                if (! $this->dashboardHasColumn($table, $column)) {
                    return $empty;
                }
            }
        }

        $activeFilter =
            $this->dashboardHasColumn('bookings', 'deleted_at');

        $systemBase = DB::table('booking_payment_rows as p')
            ->join('bookings as b', 'b.id', '=', 'p.booking_id');

        if ($activeFilter) {
            $systemBase->whereNull('b.deleted_at');
        }

        $recordedPayments = (float) (
            clone $systemBase
        )->sum('p.amount');

        $manualBase = DB::table(
            'finance_booking_transactions as t'
        )->join('bookings as b', 'b.id', '=', 't.booking_id');

        if ($activeFilter) {
            $manualBase->whereNull('b.deleted_at');
        }

        $approvedCredits = (float) (
            clone $manualBase
        )
            ->where('t.status', 'approved')
            ->where('t.entry_type', 'adjustment_credit')
            ->sum('t.amount');

        $approvedDebits = (float) (
            clone $manualBase
        )
            ->where('t.status', 'approved')
            ->where('t.direction', 'debit')
            ->sum('t.amount');

        $approvedRefunds = (float) (
            clone $manualBase
        )
            ->where('t.status', 'approved')
            ->where('t.entry_type', 'customer_refund')
            ->sum('t.amount');

        $gross = $recordedPayments + $approvedCredits;

        return [
            'gross' => round($gross, 2),
            'refunds' => round($approvedRefunds, 2),
            'net' => round($gross - $approvedDebits, 2),
        ];
    }

    public function receiptBalanceTotal(): float
    {
        if (
            ! $this->dashboardHasTable('booking_receipts')
            || ! $this->dashboardHasColumn(
                'booking_receipts',
                'balance_amount'
            )
        ) {
            return 0.0;
        }

        $query = DB::table('booking_receipts');

        // FINANCE_DASHBOARD_LEGACY_BALANCE_ISOLATION_V1_20261007
        $this->excludeLegacyLinkedBooking(
            $query,
            'booking_receipts'
        );

        return (float)
            $query->sum('balance_amount');
    }

    public function recordedSupplierPayable(): float
    {
        if (
            ! $this->dashboardHasTable('bookings')
            || ! $this->dashboardHasColumn(
                'bookings',
                'supplier_payable'
            )
        ) {
            return 0.0;
        }

        $query = DB::table('bookings')
            // FINANCE_DASHBOARD_LEGACY_SUPPLIER_ISOLATION_V1_20261007
            ->when(
                $this->dashboardHasColumn(
                    'bookings',
                    'booking_no'
                ),
                fn ($query) =>
                    $query->where(
                        'booking_no',
                        'not like',
                        'LEGACY-%'
                    )
            )
            ->whereNotIn(
                DB::raw(
                    "LOWER(TRIM("
                    ."COALESCE(status, '')"
                    ."))"
                ),
                [
                    'cancelled',
                    'canceled',
                    'draft',
                    'deleted',
                    'archived',
                    'voided',
                ]
            );

        if (
            $this->dashboardHasColumn(
                'bookings',
                'deleted_at'
            )
        ) {
            $query->whereNull(
                'deleted_at'
            );
        }

        // VISA_RECORDED_SUPPLIER_PAYABLE_TOTAL_V1_20261006
        $flightPayable =
            (float) (
                clone $query
            )->sum(
                'supplier_payable'
            );

        $visaPayable =
            $this->dashboardHasColumn(
                'bookings',
                'visa_supplier_payable'
            )
                ? (float) (
                    clone $query
                )->sum(
                    'visa_supplier_payable'
                )
                : 0.0;

        return
            $flightPayable
            + $visaPayable;
    }

    private function todayCustomerReceiptCount(
        string $date
    ): int {
        $query = $this
            ->recordedReceiptQuery($date);

        return $query
            ? $query->count()
            : 0;
    }

    // FINANCE_DASHBOARD_LEGACY_LINK_HELPER_V1_20261007
    private function excludeLegacyLinkedBooking(
        $query,
        string $table
    ) {
        if (
            ! $this->dashboardHasTable('bookings')
            || ! $this->dashboardHasColumn(
                'bookings',
                'booking_no'
            )
        ) {
            return $query;
        }

        if (
            $this->dashboardHasColumn(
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
            $this->dashboardHasColumn(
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


    private function pendingFinanceTasksCount(): int
    {
        if (! $this->dashboardHasTable('crm_tasks')) {
            return 0;
        }

        return DB::table('crm_tasks')
            ->whereNotIn(DB::raw('LOWER(COALESCE(status, ""))'), ['done', 'closed', 'completed'])
            ->where(function ($query): void {
                $query->whereRaw('LOWER(COALESCE(title, "")) like ?', ['%payment%'])
                    ->orWhereRaw('LOWER(COALESCE(title, "")) like ?', ['%receipt%'])
                    ->orWhereRaw('LOWER(COALESCE(title, "")) like ?', ['%supplier%'])
                    ->orWhereRaw('LOWER(COALESCE(related_to, "")) like ?', ['%payment%'])
                    ->orWhereRaw('LOWER(COALESCE(related_to, "")) like ?', ['%finance%']);
            })
            ->count();
    }

    private function unreconciledBookingsCount(): int
    {
        if (! $this->dashboardHasTable('bookings')) {
            return 0;
        }

        $bookingsQuery =
            DB::table('bookings');

        // FINANCE_DASHBOARD_LEGACY_RECONCILIATION_ISOLATION_V1_20261007
        if (
            $this->dashboardHasColumn(
                'bookings',
                'booking_no'
            )
        ) {
            $bookingsQuery->where(
                'booking_no',
                'not like',
                'LEGACY-%'
            );
        }

        $bookings = $bookingsQuery->get();
        $paymentSums = $this->dashboardHasTable('booking_payment_rows')
            ? DB::table('booking_payment_rows')->selectRaw('booking_id, SUM(COALESCE(amount, 0)) as total')->groupBy('booking_id')->pluck('total', 'booking_id')
            : collect();
        $receipts = $this->dashboardHasTable('booking_receipts')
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
