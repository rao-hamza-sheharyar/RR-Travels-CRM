<?php

namespace App\Http\Controllers;

use App\Services\BookingStatusPolicy;

use App\Services\FinanceDashboardService;
use App\Services\FinanceLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanceController extends Controller
{
    // FINANCE_SCHEMA_BULK_CACHE_V6_FIXED_20261008
    private ?array $financeSchemaMapCache = null;

    private function financeSchemaMap(): array
    {
        if ($this->financeSchemaMapCache !== null) {
            return $this->financeSchemaMapCache;
        }

        $tables = [
            'bookings',
            'finance_booking_transactions',
            'booking_payment_rows',
            'booking_receipts',
            'payment_link_requests',
            'finance_bank_transactions',
            'finance_bank_statements',
        ];

        $map =
            array_fill_keys(
                $tables,
                []
            );

        $placeholders =
            implode(
                ',',
                array_fill(
                    0,
                    count($tables),
                    '?'
                )
            );

        $rows =
            DB::select(
                "SELECT "
                ."TABLE_NAME AS tbl, "
                ."COLUMN_NAME AS col "
                ."FROM information_schema.COLUMNS "
                ."WHERE TABLE_SCHEMA = DATABASE() "
                ."AND TABLE_NAME IN ({$placeholders}) "
                ."ORDER BY TABLE_NAME, ORDINAL_POSITION",
                $tables
            );

        foreach ($rows as $row) {
            $table =
                (string) $row->tbl;

            $map[$table][] =
                (string) $row->col;
        }

        return $this->financeSchemaMapCache =
            $map;
    }

    private function financeHasTable(
        string $table
    ): bool {
        $map =
            $this->financeSchemaMap();

        if (
            array_key_exists(
                $table,
                $map
            )
        ) {
            return $map[$table] !== [];
        }

        return Schema::hasTable(
            $table
        );
    }

    private function financeColumns(
        string $table
    ): array {
        $map =
            $this->financeSchemaMap();

        if (
            array_key_exists(
                $table,
                $map
            )
        ) {
            return $map[$table];
        }

        return Schema::hasTable($table)
            ? Schema::getColumnListing(
                $table
            )
            : [];
    }

    private function financeHasColumn(
        string $table,
        string $column
    ): bool {
        return in_array(
            $column,
            $this->financeColumns(
                $table
            ),
            true
        );
    }

    public function __construct(
        private readonly FinanceDashboardService $dashboard,
        private readonly FinanceLedgerService $ledger,
    ) {
    }

    public function dashboard(): JsonResponse
    {
        return response()->json($this->dashboard->stats());
    }

    public function pendingTasks(): JsonResponse
    {
        $tasks = Schema::hasTable('crm_tasks')
            ? DB::table('crm_tasks')
                ->whereNotIn(DB::raw('LOWER(COALESCE(status, ""))'), ['done', 'closed', 'completed'])
                ->where(function ($query): void {
                    $query->whereRaw('LOWER(COALESCE(title, "")) like ?', ['%payment%'])
                        ->orWhereRaw('LOWER(COALESCE(title, "")) like ?', ['%receipt%'])
                        ->orWhereRaw('LOWER(COALESCE(title, "")) like ?', ['%supplier%'])
                        ->orWhereRaw('LOWER(COALESCE(related_to, "")) like ?', ['%payment%'])
                        ->orWhereRaw('LOWER(COALESCE(related_to, "")) like ?', ['%finance%']);
                })
                ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('due_date')
                ->orderByDesc('id')
                ->limit(250)
                ->get()
            : collect();

        return response()->json($tasks);
    }

    public function bookings(Request $request): JsonResponse
    {
        abort_unless($this->financeHasTable('bookings'), 404, 'Bookings table is not available.');

        $status = strtolower(trim((string) $request->query('status', 'pending')));
        $search = trim((string) $request->query('search', ''));

        // FINANCE_CLIENT_BOOKINGS_DATE_FILTER_V1
        $from = trim(
            (string) $request->query(
                'from',
                ''
            )
        );

        $to = trim(
            (string) $request->query(
                'to',
                ''
            )
        );

        // FINANCE_BOOKING_CREATOR_FILTER_V2_1
        $createdByUserId = max(
            0,
            (int) $request->query(
                'created_by_user_id',
                0
            )
        );
        $page = max(1, (int) $request->query('page', 1));
        // FINANCE_CLIENT_BOOKINGS_PAGE_250_V4_20261008
        $perPage = (int) $request->query('per_page', 25);
        $perPage =
            in_array(
                $perPage,
                [25, 50, 100, 250],
                true
            )
                ? $perPage
                : 25;
        $columns = $this->financeColumns('bookings');
        $has = fn (string $column): bool => in_array($column, $columns, true);


        $creatorQuery =
            DB::table('bookings')
                ->select([
                    'created_by_user_id',
                    'created_by_name',
                ])
                ->whereNotNull(
                    'created_by_user_id'
                )
                ->whereNotNull(
                    'created_by_name'
                )
                ->where(
                    'created_by_name',
                    '<>',
                    ''
                );

        // FINANCE_HIDE_LEGACY_BOOKINGS_V2_20261007
        if ($has('booking_no')) {
            $creatorQuery->where(
                'bookings.booking_no',
                'not like',
                'LEGACY-%'
            );
        }

        if ($has('deleted_at')) {
            $creatorQuery->whereNull(
                'bookings.deleted_at'
            );
        }

        if ($has('status')) {
            $creatorQuery->whereNotIn(
                DB::raw(
                    'LOWER(COALESCE(bookings.status, ""))'
                ),
                [
                    'draft',
                    'deleted',
                    'archived',
                ]
            );
        }

        $creatorFilters =
            $creatorQuery
                ->orderBy(
                    'created_by_name'
                )
                ->get()
                ->unique(
                    fn (object $row): int =>
                        (int) $row->created_by_user_id
                )
                ->map(
                    fn (object $row): array => [
                        'id' =>
                            (int) $row->created_by_user_id,

                        'name' =>
                            trim(
                                (string) $row->created_by_name
                            ),
                    ]
                )
                ->filter(
                    fn (array $row): bool =>
                        $row['id'] > 0
                        && $row['name'] !== ''
                )
                ->values();

        $query = DB::table('bookings')->select('bookings.*');

        // FINANCE_CLIENT_BOOKINGS_LEGACY_ISOLATION_V2_20261007
        if ($has('booking_no')) {
            $query->where(
                'bookings.booking_no',
                'not like',
                'LEGACY-%'
            );
        }

        // FINANCE_CLIENT_BOOKINGS_REFUND_STATUS_V1
        // FINANCE_REFUND_PREFETCH_V5_20261008
        $refundTransactionColumns =
            $this->financeHasTable(
                'finance_booking_transactions'
            )
                ? $this->financeColumns(
                    'finance_booking_transactions'
                )
                : [];

        $refundTrackingAvailable =
            in_array(
                'booking_id',
                $refundTransactionColumns,
                true
            )
            && in_array(
                'entry_type',
                $refundTransactionColumns,
                true
            )
            && in_array(
                'status',
                $refundTransactionColumns,
                true
            );

        $refundBookingIds =
            $refundTrackingAvailable
                ? DB::table(
                    'finance_booking_transactions'
                )
                    ->where(
                        'entry_type',
                        'customer_refund'
                    )
                    ->whereRaw(
                        'LOWER(COALESCE(status, "")) <> ?',
                        ['voided']
                    )
                    ->whereNotNull(
                        'booking_id'
                    )
                    ->distinct()
                    ->pluck(
                        'booking_id'
                    )
                    ->map(
                        fn ($id): int =>
                            (int) $id
                    )
                    ->filter(
                        fn (int $id): bool =>
                            $id > 0
                    )
                    ->values()
                : collect();

        $refundBookingLookup =
            array_fill_keys(
                $refundBookingIds->all(),
                true
            );

        $applyRefundFilter =
            function (
                $builder,
                bool $include
            ) use (
                $refundTrackingAvailable,
                $refundBookingIds
            ): void {
                if (
                    ! $refundTrackingAvailable
                ) {
                    if ($include) {
                        $builder->whereRaw(
                            '1 = 0'
                        );
                    }

                    return;
                }

                if (
                    $refundBookingIds->isEmpty()
                ) {
                    if ($include) {
                        $builder->whereRaw(
                            '1 = 0'
                        );
                    }

                    return;
                }

                if ($include) {
                    $builder->whereIn(
                        'bookings.id',
                        $refundBookingIds->all()
                    );

                    return;
                }

                $builder->whereNotIn(
                    'bookings.id',
                    $refundBookingIds->all()
                );
            };

        if ($has('deleted_at')) {
            $query->whereNull('bookings.deleted_at');
        }

        if ($has('status')) {
            $query->whereNotIn(
                DB::raw('LOWER(COALESCE(bookings.status, ""))'),
                ['draft', 'deleted', 'archived']
            );
        }

        // BOOKING_STATUS_SHARED_POLICY_V1_20261007
        // Search narrows the selected status bucket; it must
        // never move an Issued booking into Pending or vice versa.
        if ($status === 'refund') {
            $applyRefundFilter(
                $query,
                true
            );
        } elseif (
            $status !== 'all'
            && $status !== 'search'
            && $has('status')
        ) {
            $bucketStatuses =
                BookingStatusPolicy::forBucket(
                    $status
                );

            if ($bucketStatuses === []) {
                $bucketStatuses =
                    BookingStatusPolicy::forBucket(
                        'pending'
                    );
            }

            $query->whereIn(
                DB::raw(
                    'LOWER(TRIM(COALESCE(bookings.status, "")))'
                ),
                $bucketStatuses
            );

            $applyRefundFilter(
                $query,
                false
            );
        }

        if ($search !== '') {
            $bookingNumberSearch = null;

            if (
                $has('booking_no')
                && preg_match(
                    '/^(?:RR[-\\s]*)?(\\d+)$/i',
                    $search,
                    $bookingNumberMatch
                )
            ) {
                $bookingNumberSearch =
                    'RR-'.ltrim(
                        $bookingNumberMatch[1],
                        '0'
                    );

                if ($bookingNumberSearch === 'RR-') {
                    $bookingNumberSearch = 'RR-0';
                }
            }

            if ($bookingNumberSearch !== null) {
                $query->where(
                    'bookings.booking_no',
                    '=',
                    $bookingNumberSearch
                );
            } else {
                $searchColumns = array_values(array_filter([
                    'booking_no',
                    'client_ticket_number',
                    'customer_name',
                    'customer_phone',
                    'phone_no',
                    'customer_email',
                    'email',
                    'destination',
                    'destination_airport',
                    'departure_airport',
                    'pnr',
                    'airline',
                    'flight_supplier',
                    'supplier_reference',
                ], $has));

                if ($searchColumns !== []) {
                    $query->where(
                        function ($nested) use (
                            $searchColumns,
                            $search
                        ): void {
                            foreach ($searchColumns as $column) {
                                $nested->orWhere(
                                    "bookings.{$column}",
                                    'like',
                                    "%{$search}%"
                                );
                            }
                        }
                    );
                }
            }
        }

        if ($createdByUserId > 0) {
            $query->where(
                'bookings.created_by_user_id',
                $createdByUserId
            );
        }

        $dateColumn = $has('booking_date')
            ? 'bookings.booking_date'
            : (
                $has('created_at')
                    ? 'bookings.created_at'
                    : null
            );

        if (
            $dateColumn !== null
            && $from !== ''
        ) {
            $query->whereDate(
                $dateColumn,
                '>=',
                $from
            );
        }

        if (
            $dateColumn !== null
            && $to !== ''
        ) {
            $query->whereDate(
                $dateColumn,
                '<=',
                $to
            );
        }

        $total = (clone $query)->count();
        $orderColumn = $has('booking_date')
            ? 'bookings.booking_date'
            : ($has('created_at') ? 'bookings.created_at' : 'bookings.id');

        $bookings = $query
            ->orderByDesc($orderColumn)
            ->orderByDesc('bookings.id')
            ->forPage($page, $perPage)
            ->get();

        foreach ($bookings as $booking) {
            $booking->has_customer_refund =
                isset(
                    $refundBookingLookup[
                        (int) $booking->id
                    ]
                )
                    ? 1
                    : 0;
        }

        $bookingIds = $bookings->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $paymentsByBooking = collect();
        if (
            $bookingIds !== []
            && $this->financeHasTable('booking_payment_rows')
            && $this->financeHasColumn('booking_payment_rows', 'booking_id')
        ) {
            $paymentsByBooking = DB::table('booking_payment_rows')
                ->whereIn('booking_id', $bookingIds)
                ->orderBy('id')
                ->get()
                ->groupBy(fn (object $row): int => (int) $row->booking_id);
        }

        $receiptsByBooking = collect();
        if (
            $bookingIds !== []
            && $this->financeHasTable('booking_receipts')
            && $this->financeHasColumn('booking_receipts', 'booking_id')
        ) {
            $receiptsByBooking = DB::table('booking_receipts')
                ->whereIn('booking_id', $bookingIds)
                ->orderByDesc('id')
                ->get()
                ->unique(fn (object $row): int => (int) $row->booking_id)
                ->keyBy(fn (object $row): int => (int) $row->booking_id);
        }

        // FINANCE_CLIENT_BOOKINGS_BANK_CHARGES_V1
        $bankChargesByBooking =
            $this->customerBankChargesByBooking(
                $paymentsByBooking
            );

        // FINANCE_CLIENT_BOOKINGS_BATCH_SUPPLIER_DUE_V1_20261008
        $supplierDueByBooking =
            $this->ledger
                ->bookingSupplierDueMap(
                    $bookings
                );

        // FIN_NET_REFUNDS_V1: read only approved refunds, per booking.
        $approvedRefundByBooking = [];

        if (
            $refundTrackingAvailable
            && in_array('amount', $refundTransactionColumns, true)
            && $bookings->isNotEmpty()
        ) {
            $approvedRefundByBooking =
                DB::table('finance_booking_transactions')
                    ->whereIn('booking_id', $bookings->pluck('id')->all())
                    ->where('entry_type', 'customer_refund')
                    ->where('status', 'approved')
                    ->select('booking_id')
                    ->selectRaw('SUM(amount) as refund_amount')
                    ->groupBy('booking_id')
                    ->pluck('refund_amount', 'booking_id')
                    ->all();
        }

        foreach ($bookings as $booking) {
            $booking->approved_customer_refunds = (float) (
                $approvedRefundByBooking[(int) $booking->id] ?? 0
            );
        }

        $rows = $bookings
            ->map(fn (object $booking): array => $this->bookingFinanceRow(
                $booking,
                $paymentsByBooking->get((int) $booking->id, collect()),
                $receiptsByBooking->get((int) $booking->id),
                $bankChargesByBooking[
                    (int) $booking->id
                ] ?? null,
                $supplierDueByBooking[
                    (int) $booking->id
                ] ?? null,
            ))
            ->values();

        return response()->json([
            'data' => $rows,
            'filters' => [
                'creators' => $creatorFilters,
            ],

            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'data_quality' => [
                'customer_paid_source' => 'booking_payment_rows first; latest booking_receipt second; bookings.paid_amount fallback',
                'customer_balance_source' => 'booking total minus resolved customer paid',
                'supplier_payment_tracking_available' => $this->ledger->available(),
                'supplier_note' => $this->ledger->available()
                    ? 'Supplier due uses recorded supplier payable less approved booking-linked supplier payments.'
                    : 'Finance ledger migration has not been applied yet.',
                'reporting_timezone' => FinanceLedgerService::TIMEZONE,
            ],
        ]);
    }

    public function inquiries(Request $request): JsonResponse
    {
        $status = strtolower((string) $request->query('status', 'new'));
        $query = DB::table('crm_leads')
            ->when(
                Schema::hasColumn('crm_leads', 'deleted_at'),
                fn ($builder) => $builder->whereNull('crm_leads.deleted_at')
            );

        if ($status === 'picked') {
            $query->whereNotNull('assigned_agent_id');
        } elseif ($status === 'closed') {
            $statusColumn = Schema::hasColumn('crm_leads', 'inquiry_status') ? 'inquiry_status' : 'stage';
            $query->whereIn(DB::raw('LOWER(COALESCE('.$statusColumn.', ""))'), ['closed', 'converted', 'lost', 'completed']);
        } else {
            $query->where(function ($nested): void {
                $statusColumn = Schema::hasColumn('crm_leads', 'inquiry_status') ? 'inquiry_status' : 'stage';
                $nested->whereNull('assigned_agent_id')
                    ->orWhereIn(DB::raw('LOWER(COALESCE('.$statusColumn.', ""))'), ['new', 'new lead']);
            });
        }

        return response()->json($query->orderByDesc('created_at')->limit(200)->get());
    }

    public function accounts(): JsonResponse
    {
        $today = now(FinanceLedgerService::TIMEZONE)->toDateString();
        $summary = $this->ledger->available() ? $this->ledger->summary($today, $today) : null;

        return response()->json([
            'ledgers' => $this->ledgerRows(),
            'summary' => $summary,
            'entries' => $this->ledger->available() ? $this->ledger->recentLedger($today, $today, 100) : [],
            'sections' => [
                'Customer receipt ledger',
                'Supplier payment ledger',
                'Expense ledger',
                'Payment method totals',
                'Supplier outstanding balances',
                'Booking profitability',
                'Reconciliation exceptions',
                'Excel-compatible exports',
            ],
            'data_quality' => [
                'double_entry_available' => false,
                'supplier_payment_tracking_available' => $this->ledger->available(),
                'expense_ledger_available' => $this->ledger->available(),
                'profit_available' => $this->ledger->available(),
                'approval_required' => true,
                'message' => $this->ledger->available()
                    ? 'Live operational finance ledger active. Approved entries only are included in totals.'
                    : 'Finance ledger migration has not been applied yet.',
            ],
        ]);
    }

    public function suppliers(): JsonResponse
    {
        if ($this->ledger->available()) {
            return response()->json([
                'data' => $this->ledger->supplierBalances()->map(fn (array $row): array => [
                    ...$row,
                    'ticket_cost_total' => $row['recorded_ticket_cost'],
                    'supplier_paid' => $row['net_paid'],
                    'supplier_due' => $row['outstanding'],
                ])->values(),
                'data_quality' => [
                    'supplier_payment_tracking_available' => true,
                    'approval_required' => true,
                    'message' => 'Live supplier ledger active. Paid and due totals use approved transactions only.',
                ],
            ]);
        }

        if (! Schema::hasTable('bookings') || ! Schema::hasColumn('bookings', 'flight_supplier')) {
            return response()->json([
                'data' => [],
                'data_quality' => [
                    'supplier_payment_tracking_available' => false,
                    'message' => 'Finance ledger migration has not been applied yet.',
                ],
            ]);
        }

        $selects = ['flight_supplier', DB::raw('COUNT(*) as bookings_count')];

        if (Schema::hasColumn('bookings', 'ticket_cost')) {
            $selects[] = DB::raw('SUM(COALESCE(ticket_cost, 0)) as ticket_cost_total');
        }

        if (Schema::hasColumn('bookings', 'supplier_payable')) {
            $selects[] = DB::raw('SUM(COALESCE(supplier_payable, 0)) as recorded_supplier_payable');
        }

        $rows = DB::table('bookings')
            // FINANCE_SUPPLIER_LEGACY_ISOLATION_V2_20261007
            ->when(
                Schema::hasColumn(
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
            ->whereNotNull('flight_supplier')
            ->where('flight_supplier', '!=', '')
            ->groupBy('flight_supplier')
            ->orderBy('flight_supplier')
            ->get($selects)
            ->map(fn (object $row): array => [
                'name' => $row->flight_supplier,
                'bookings_count' => (int) $row->bookings_count,
                'ticket_cost_total' => (float) ($row->ticket_cost_total ?? 0),
                'recorded_supplier_payable' => (float) ($row->recorded_supplier_payable ?? 0),
                'supplier_paid' => null,
                'supplier_due' => null,
            ])
            ->values();

        return response()->json([
            'data' => $rows,
            'data_quality' => [
                'supplier_payment_tracking_available' => false,
                'message' => 'Finance ledger migration has not been applied yet.',
            ],
        ]);
    }

    private function bookingFinanceRow(
        object $booking,
        $payments,
        ?object $receipt,
        ?array $bankCharges = null,
        ?float $supplierDue = null
    ): array
    {
        $paymentRowsCount = $payments->count();
        $paymentRowsTotal = (float) $payments->sum(fn (object $row): float => (float) ($row->amount ?? 0));
        $receiptPaid = (float) ($receipt->paid_amount ?? 0);
        $bookingPaid = (float) ($booking->paid_amount ?? 0);

        if ($paymentRowsCount > 0) {
            $customerPaid = $paymentRowsTotal;
            $customerPaidSource = 'Payment rows';
        } elseif ($receipt) {
            $customerPaid = $receiptPaid;
            $customerPaidSource = 'Receipt';
        } else {
            $customerPaid = $bookingPaid;
            $customerPaidSource = 'Booking fallback';
        }

        // Keep gross payment records untouched.
        $customerGrossPaid = $customerPaid;
        $approvedRefund = max(
            0.0,
            (float) ($booking->approved_customer_refunds ?? 0)
        );

        // Payment rows are the gross source.
        // Legacy sources without rows need reconciliation first.
        $refundApplied = $paymentRowsCount > 0
            ? $approvedRefund
            : 0.0;

        $customerPaid = round(
            $customerGrossPaid - $refundApplied,
            2
        );

        if ($refundApplied > 0) {
            $customerPaidSource .= ' less approved refunds';
        }

        $bookingTotal = (float) ($booking->total_amount ?? 0);
        $salePrice = (float) ($booking->sale_price ?? 0);
        $receiptTotal = (float) ($receipt->total_amount ?? 0);
        $total = $bookingTotal > 0 ? $bookingTotal : ($salePrice > 0 ? $salePrice : $receiptTotal);
        // FINANCE_CUSTOMER_SIGNED_BALANCE_V1
        // Positive = customer owes us.
        // Negative = customer credit / refundable overpayment.
        $customerBalance = round(
            $total - $customerPaid,
            2
        );
        $recordedReceiptBalance = $receipt ? (float) ($receipt->balance_amount ?? 0) : null;

        $reconciliationIssues = [];

        if ($approvedRefund > 0 && $paymentRowsCount === 0) {
            $reconciliationIssues[] =
                'Approved refund requires legacy payment reconciliation';
        }

        if ($paymentRowsCount > 0 && abs($bookingPaid - $paymentRowsTotal) > 0.01) {
            $reconciliationIssues[] = 'Booking paid amount differs from payment rows';
        }
        if ($receipt && abs($receiptPaid - $customerGrossPaid) > 0.01) {
            $reconciliationIssues[] = 'Receipt paid amount differs from resolved payments';
        }
        if ($receipt && abs($recordedReceiptBalance - round($total - $customerGrossPaid, 2)) > 0.01) {
            $reconciliationIssues[] = 'Receipt balance differs from calculated customer balance';
        }
        if ($customerPaid > $total && $total >= 0) {
            $reconciliationIssues[] = 'Customer paid exceeds booking total';
        }

        return [
            ...(array) $booking,
            'finance_total' => $total,
            'customer_paid_gross' => $customerGrossPaid,
            'approved_customer_refunds_total' => $approvedRefund,
            'customer_refund_applied' => $refundApplied,
            'customer_paid' => $customerPaid,
            'customer_paid_source' => $customerPaidSource,
            'customer_balance' => $customerBalance,
            'recorded_receipt_balance' => $recordedReceiptBalance,
            'payment_methods' => $payments->pluck('method')->filter()->unique()->values()->all(),
            'payment_rows_count' => $paymentRowsCount,

            'bank_charges_actual' =>
                (float) (
                    $bankCharges['amount']
                    ?? 0
                ),

            'bank_charges_status' =>
                $bankCharges['status']
                ?? (
                    $paymentRowsCount > 0
                        ? 'actual'
                        : 'none'
                ),

            'bank_charges_pending_count' =>
                (int) (
                    $bankCharges['pending_count']
                    ?? 0
                ),

            'receipt_status' => $receipt?->status,
            'receipt_no' => $receipt?->receipt_no,
            'ticket_cost_recorded' => (float) ($booking->ticket_cost ?? 0),
            // FINANCE_SUPPLIER_PAYABLE_CANONICAL_V3_VISA
            'supplier_payable_recorded' =>
                (float) (
                    (
                        (float) (
                            $booking->supplier_payable
                            ?? 0
                        ) > 0
                            ? (float) $booking->supplier_payable
                            : (float) (
                                $booking->ticket_cost
                                ?? 0
                            )
                    )
                    + max(
                        0,
                        (float) (
                            $booking->visa_supplier_payable
                            ?? 0
                        )
                    )
                ),
            'supplier_payment_tracking_available' => $this->ledger->available(),
            'supplier_due' => $supplierDue,
            'reconciliation_status' => $reconciliationIssues === [] ? 'matched' : 'review',
            'reconciliation_issues' => $reconciliationIssues,
        ];
    }


    // FINANCE_CLIENT_BOOKINGS_BANK_CHARGES_V1
    private function customerBankChargesByBooking(
        $paymentsByBooking
    ): array {
        if ($paymentsByBooking->isEmpty()) {
            return [];
        }

        $bookingIds =
            $paymentsByBooking
                ->keys()
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->filter(
                    fn (int $id): bool =>
                        $id > 0
                )
                ->values()
                ->all();

        $stripeByBooking = collect();

        if (
            $bookingIds !== []
            && $this->financeHasTable(
                'payment_link_requests'
            )
        ) {
            $stripeByBooking =
                DB::table(
                    'payment_link_requests'
                )
                    ->whereIn(
                        'booking_id',
                        $bookingIds
                    )
                    ->where(
                        'status',
                        'paid'
                    )
                    ->whereNotNull(
                        'stripe_fee'
                    )
                    ->orderByDesc(
                        'paid_at'
                    )
                    ->orderByDesc(
                        'id'
                    )
                    ->get([
                        'id',
                        'booking_id',
                        'request_no',
                        'stripe_payment_intent_id',
                        'stripe_checkout_session_id',
                        'stripe_charge_id',
                        'balance_transaction_id',
                        'amount',
                        'paid_amount',
                        'gross_amount',
                        'stripe_fee',
                        'paid_at',
                    ])
                    ->groupBy(
                        fn (object $row): int =>
                            (int) $row->booking_id
                    );
        }

        $statementCharges = collect();

        if (
            $this->financeHasTable(
                'finance_bank_transactions'
            )
            && $this->financeHasTable(
                'finance_bank_statement_imports'
            )
        ) {
            $minTimestamp = null;
            $maxTimestamp = null;

            foreach (
                $paymentsByBooking
                as $payments
            ) {
                foreach (
                    $payments
                    as $payment
                ) {
                    if (
                        ! filled(
                            $payment->payment_date
                            ?? null
                        )
                    ) {
                        continue;
                    }

                    $timestamp =
                        strtotime(
                            (string)
                            $payment->payment_date
                        );

                    if (
                        $timestamp === false
                    ) {
                        continue;
                    }

                    $minTimestamp =
                        $minTimestamp === null
                            ? $timestamp
                            : min(
                                $minTimestamp,
                                $timestamp
                            );

                    $maxTimestamp =
                        $maxTimestamp === null
                            ? $timestamp
                            : max(
                                $maxTimestamp,
                                $timestamp
                            );
                }
            }

            $statementQuery =
                DB::table(
                    'finance_bank_transactions as transaction'
                )
                    ->join(
                        'finance_bank_statement_imports as statement',
                        'statement.id',
                        '=',
                        'transaction.import_id'
                    )
                    ->where(
                        'transaction.money_out',
                        '>',
                        0
                    )
                    ->where(
                        function ($status): void {
                            $status
                                ->whereNull(
                                    'transaction.status'
                                )
                                ->orWhere(
                                    'transaction.status',
                                    '!=',
                                    'ignored'
                                );
                        }
                    );

            if (
                $minTimestamp !== null
                && $maxTimestamp !== null
            ) {
                $statementQuery
                    ->whereBetween(
                        'transaction.transaction_date',
                        [
                            date(
                                'Y-m-d',
                                strtotime(
                                    '-10 days',
                                    $minTimestamp
                                )
                            ),

                            date(
                                'Y-m-d',
                                strtotime(
                                    '+10 days',
                                    $maxTimestamp
                                )
                            ),
                        ]
                    );
            }

            $statementCharges =
                $statementQuery
                    ->orderByDesc(
                        'transaction.transaction_date'
                    )
                    ->orderByDesc(
                        'transaction.id'
                    )
                    ->get([
                        'transaction.id',
                        'transaction.transaction_date',
                        'transaction.description',
                        'transaction.reference',
                        'transaction.money_out',
                        'transaction.currency',
                        'statement.bank_name',
                        'statement.account_name',
                        'statement.account_last4',
                    ]);
        }

        $result = [];

        foreach (
            $paymentsByBooking
            as $bookingId => $payments
        ) {
            $actualTotal = 0.0;
            $resolvedCount = 0;
            $pendingCount = 0;
            $nonCashCount = 0;

            foreach (
                $payments
                as $payment
            ) {
                $method = trim(
                    (string) (
                        $payment->method
                        ?? ''
                    )
                );

                if ($method === 'Cash') {
                    continue;
                }

                $nonCashCount++;

                $charge = null;

                if ($method === 'Stripe') {
                    $references =
                        collect([
                            $payment
                                ->payment_reference
                                ?? null,

                            $payment
                                ->reference_note
                                ?? null,
                        ])
                            ->filter()
                            ->map(
                                fn ($value): string =>
                                    trim(
                                        (string)
                                        $value
                                    )
                            )
                            ->values();

                    if (
                        $references
                            ->isNotEmpty()
                    ) {
                        $amount = round(
                            (float) (
                                $payment->amount
                                ?? 0
                            ),
                            2
                        );

                        $candidates =
                            $stripeByBooking
                                ->get(
                                    (int)
                                    $bookingId,
                                    collect()
                                );

                        foreach (
                            $candidates
                            as $candidate
                        ) {
                            $candidateReferences =
                                collect([
                                    $candidate
                                        ->request_no
                                        ?? null,

                                    $candidate
                                        ->stripe_payment_intent_id
                                        ?? null,

                                    $candidate
                                        ->stripe_checkout_session_id
                                        ?? null,

                                    $candidate
                                        ->stripe_charge_id
                                        ?? null,

                                    $candidate
                                        ->balance_transaction_id
                                        ?? null,
                                ])
                                    ->filter()
                                    ->map(
                                        fn ($value): string =>
                                            trim(
                                                (string)
                                                $value
                                            )
                                    );

                            if (
                                $references
                                    ->intersect(
                                        $candidateReferences
                                    )
                                    ->isEmpty()
                            ) {
                                continue;
                            }

                            $gross = round(
                                (float) (
                                    $candidate
                                        ->gross_amount
                                    ?? $candidate
                                        ->paid_amount
                                    ?? $candidate
                                        ->amount
                                    ?? 0
                                ),
                                2
                            );

                            if (
                                abs(
                                    $gross
                                    - $amount
                                ) >= 0.01
                            ) {
                                continue;
                            }

                            $charge =
                                round(
                                    (float)
                                    $candidate
                                        ->stripe_fee,
                                    2
                                );

                            break;
                        }
                    }
                } else {
                    $needles =
                        collect([
                            $payment
                                ->payment_reference
                                ?? null,

                            $payment
                                ->reference_note
                                ?? null,
                        ])
                            ->map(
                                fn ($value): string =>
                                    strtolower(
                                        trim(
                                            (string)
                                            $value
                                        )
                                    )
                            )
                            ->filter(
                                fn (
                                    string $value
                                ): bool =>
                                    mb_strlen(
                                        $value
                                    ) >= 4
                            )
                            ->unique()
                            ->values();

                    if (
                        $needles
                            ->isNotEmpty()
                    ) {
                        $paymentTimestamp =
                            filled(
                                $payment
                                    ->payment_date
                                ?? null
                            )
                                ? strtotime(
                                    (string)
                                    $payment
                                        ->payment_date
                                )
                                : false;

                        foreach (
                            $statementCharges
                            as $transaction
                        ) {
                            if (
                                $paymentTimestamp
                                !== false
                            ) {
                                $transactionTimestamp =
                                    strtotime(
                                        (string)
                                        $transaction
                                            ->transaction_date
                                    );

                                if (
                                    $transactionTimestamp
                                    === false
                                ) {
                                    continue;
                                }

                                $minimum =
                                    strtotime(
                                        '-10 days',
                                        $paymentTimestamp
                                    );

                                $maximum =
                                    strtotime(
                                        '+10 days',
                                        $paymentTimestamp
                                    );

                                if (
                                    $transactionTimestamp
                                        < $minimum
                                    || $transactionTimestamp
                                        > $maximum
                                ) {
                                    continue;
                                }
                            }

                            $text = strtolower(
                                trim(
                                    (string) (
                                        $transaction
                                            ->description
                                        ?? ''
                                    )
                                    .' '
                                    .(string) (
                                        $transaction
                                            ->reference
                                        ?? ''
                                    )
                                )
                            );

                            $isCharge =
                                preg_match(
                                    '/\bcharges?\b|\bfees?\b|\bcommission\b|non-gbp trans/i',
                                    $text
                                ) === 1;

                            if (! $isCharge) {
                                continue;
                            }

                            $matchesReference =
                                $needles
                                    ->contains(
                                        fn (
                                            string $needle
                                        ): bool =>
                                            str_contains(
                                                $text,
                                                $needle
                                            )
                                    );

                            if (
                                ! $matchesReference
                            ) {
                                continue;
                            }

                            $charge =
                                round(
                                    (float)
                                    $transaction
                                        ->money_out,
                                    2
                                );

                            break;
                        }
                    }
                }

                if ($charge === null) {
                    $pendingCount++;

                    continue;
                }

                $actualTotal += $charge;
                $resolvedCount++;
            }

            $status =
                $pendingCount > 0
                    ? (
                        $resolvedCount > 0
                            ? 'partial'
                            : 'pending'
                    )
                    : (
                        $nonCashCount > 0
                            ? 'actual'
                            : 'actual'
                    );

            $result[
                (int) $bookingId
            ] = [
                'amount' =>
                    round(
                        $actualTotal,
                        2
                    ),

                'status' =>
                    $status,

                'pending_count' =>
                    $pendingCount,

                'resolved_count' =>
                    $resolvedCount,

                'non_cash_count' =>
                    $nonCashCount,
            ];
        }

        return $result;
    }

    private function ledgerRows(): array
    {
        $today = now(FinanceLedgerService::TIMEZONE)->toDateString();
        $summary = $this->ledger->available() ? $this->ledger->summary($today, $today) : null;

        return [
            ['account' => 'Customer receipts', 'today' => $this->dashboard->customerReceipts($today), 'type' => 'receipt'],
            ['account' => 'Bank transfer', 'today' => $this->dashboard->paymentMethodTotal('Bank Transfer', $today) + $this->dashboard->paymentMethodTotal('Bank', $today), 'type' => 'receipt'],
            ['account' => 'Card payments', 'today' => $this->dashboard->cardTotal($today), 'type' => 'receipt'],
            ['account' => 'Stripe', 'today' => $this->dashboard->paymentMethodTotal('Stripe', $today), 'type' => 'receipt'],
            ['account' => 'Cash', 'today' => $this->dashboard->paymentMethodTotal('Cash', $today), 'type' => 'receipt'],
            ['account' => 'Other payment methods', 'today' => $this->dashboard->otherPaymentTotal($today), 'type' => 'receipt'],
            ['account' => 'Approved supplier payments', 'today' => $summary['supplier_payments'] ?? null, 'type' => 'supplier payment'],
            ['account' => 'Approved operating expenses', 'today' => $summary['approved_expenses'] ?? null, 'type' => 'expense'],
            ['account' => 'Gross profit', 'today' => $summary['gross_profit'] ?? null, 'type' => 'profit'],
            ['account' => 'Net profit', 'today' => $summary['net_profit'] ?? null, 'type' => 'profit'],
            ['account' => 'Supplier outstanding', 'today' => $summary['supplier_outstanding'] ?? null, 'type' => 'liability'],
            ['account' => 'Stored receipt balance', 'today' => $this->dashboard->receiptBalanceTotal(), 'type' => 'balance'],
            ['account' => 'Recorded supplier payable', 'today' => $this->dashboard->recordedSupplierPayable(), 'type' => 'recorded value'],
        ];
    }

    // BOOKING_STATUS_SHARED_BUCKETS_V1_20261007
    private function statusBuckets(): array
    {
        return BookingStatusPolicy::buckets();
    }
}
