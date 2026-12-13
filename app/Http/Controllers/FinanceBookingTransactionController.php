<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class FinanceBookingTransactionController extends Controller
{
    private const ENTRY_TYPES = [
        'customer_receipt',
        'customer_refund',
        'adjustment_credit',
        'adjustment_debit',
    ];

    private const PAYMENT_METHODS = [
        'Bank',
        'Bank Transfer',
        'Cash',
        'Card',
        'Stripe',
        'Cheque',
        'Adjustment',
        'Other',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $bookingId = $request->integer('booking_id');

        $status = strtolower(
            trim(
                (string) $request->query(
                    'status',
                    'all'
                )
            )
        );

        $kind = strtolower(
            trim(
                (string) $request->query(
                    'kind',
                    'all'
                )
            )
        );

        $search = strtolower(
            trim(
                (string) $request->query(
                    'search',
                    ''
                )
            )
        );

        $manualQuery = DB::table(
            'finance_booking_transactions as t'
        )
            ->join(
                'bookings as b',
                'b.id',
                '=',
                't.booking_id'
            )
            ->leftJoin(
                'users as creator',
                'creator.id',
                '=',
                't.created_by'
            )
            ->leftJoin(
                'users as approver',
                'approver.id',
                '=',
                't.approved_by'
            )
            ->select([
                't.id',
                't.booking_id',
                'b.booking_no',
                'b.customer_name',
                'b.total_amount as booking_total',
                'b.paid_amount as stored_paid_amount',
                't.entry_type',
                't.direction',
                't.amount',
                't.transaction_date',
                't.payment_method',
                't.reference',
                't.description',
                't.notes',
                't.currency',
                't.status',
                't.created_by',
                'creator.name as created_by_name',
                't.approved_by',
                'approver.name as approved_by_name',
                't.approved_at',
                't.voided_by',
                't.voided_at',
                't.void_reason',
                't.created_at',
                't.updated_at',
            ]);
        // FINANCE_MANUAL_RECEIPT_BOOKING_SYNC_V4
        // Approved customer receipts are represented by
        // booking_payment_rows. The manual request remains
        // stored for audit but is not displayed twice.
        $manualQuery->where(
            function ($query): void {
                $query
                    ->where(
                        't.entry_type',
                        '!=',
                        'customer_receipt'
                    )
                    ->orWhere(
                        't.status',
                        '!=',
                        'approved'
                    );
            }
        );



        if ($bookingId > 0) {
            $manualQuery->where(
                't.booking_id',
                $bookingId
            );
        }

        if (
            in_array(
                $status,
                [
                    'pending',
                    'approved',
                    'voided',
                ],
                true
            )
        ) {
            $manualQuery->where(
                't.status',
                $status
            );
        }

        if (
            in_array(
                $kind,
                self::ENTRY_TYPES,
                true
            )
        ) {
            $manualQuery->where(
                't.entry_type',
                $kind
            );
        }

        if ($search !== '') {
            $manualQuery->where(
                function ($query) use ($search): void {
                    $like = '%'.$search.'%';

                    $query
                        ->whereRaw(
                            'LOWER(COALESCE(b.booking_no, "")) LIKE ?',
                            [$like]
                        )
                        ->orWhereRaw(
                            'LOWER(COALESCE(b.customer_name, "")) LIKE ?',
                            [$like]
                        )
                        ->orWhereRaw(
                            'LOWER(COALESCE(t.reference, "")) LIKE ?',
                            [$like]
                        )
                        ->orWhereRaw(
                            'LOWER(COALESCE(t.description, "")) LIKE ?',
                            [$like]
                        );
                }
            );
        }

        $manualRows = $manualQuery
            ->orderByDesc('t.transaction_date')
            ->orderByDesc('t.id')
            ->limit(1000)
            ->get()
            ->map(
                function ($row): array {
                    $record = (array) $row;

                    $record['source'] =
                        'manual';

                    $record['source_label'] =
                        'Finance transaction';

                    $record['entry_type_label'] =
                        $this->entryTypeLabel(
                            (string) $row->entry_type
                        );

                    $record['can_modify'] =
                        true;

                    return $record;
                }
            );

        $systemRows = collect();

        $includeSystemReceipts =
            (
                $status === 'all'
                || $status === 'approved'
            )
            && (
                $kind === 'all'
                || $kind === 'customer_receipt'
            );

        if (
            $includeSystemReceipts
            && Schema::hasTable(
                'booking_payment_rows'
            )
        ) {
            $systemQuery = DB::table(
                'booking_payment_rows as p'
            )
                ->join(
                    'bookings as b',
                    'b.id',
                    '=',
                    'p.booking_id'
                )
                ->select([
                    'p.id',
                    'p.booking_id',
                    'b.booking_no',
                    'b.customer_name',
                    'b.total_amount as booking_total',
                    'b.paid_amount as stored_paid_amount',
                    'p.amount',
                    'p.payment_date',
                    'p.method',
                    'p.payment_reference',
                    'p.reference_note',
                    'p.created_at',
                    'p.updated_at',
                ]);

            if ($bookingId > 0) {
                $systemQuery->where(
                    'p.booking_id',
                    $bookingId
                );
            }

            if ($search !== '') {
                $systemQuery->where(
                    function ($query) use ($search): void {
                        $like = '%'.$search.'%';

                        $query
                            ->whereRaw(
                                'LOWER(COALESCE(b.booking_no, "")) LIKE ?',
                                [$like]
                            )
                            ->orWhereRaw(
                                'LOWER(COALESCE(b.customer_name, "")) LIKE ?',
                                [$like]
                            )
                            ->orWhereRaw(
                                'LOWER(COALESCE(p.payment_reference, "")) LIKE ?',
                                [$like]
                            )
                            ->orWhereRaw(
                                'LOWER(COALESCE(p.reference_note, "")) LIKE ?',
                                [$like]
                            );
                    }
                );
            }

            $systemRows = $systemQuery
                ->orderByDesc('p.payment_date')
                ->orderByDesc('p.id')
                ->limit(1000)
                ->get()
                ->map(
                    static function ($row): array {
                        return [
                            'id' =>
                                'payment-row-'.$row->id,

                            'source_id' =>
                                (int) $row->id,

                            'source' =>
                                'booking_payment_rows',

                            'source_label' =>
                                'System receipt',

                            'booking_id' =>
                                (int) $row->booking_id,

                            'booking_no' =>
                                $row->booking_no,

                            'customer_name' =>
                                $row->customer_name,

                            'booking_total' =>
                                (float) $row->booking_total,

                            'stored_paid_amount' =>
                                (float) $row->stored_paid_amount,

                            'entry_type' =>
                                'customer_receipt',

                            'entry_type_label' =>
                                'Customer Receipt',

                            'direction' =>
                                'credit',

                            'amount' =>
                                (float) $row->amount,

                            'transaction_date' =>
                                $row->payment_date,

                            'payment_method' =>
                                $row->method,

                            'reference' =>
                                $row->payment_reference
                                ?: $row->reference_note,

                            'description' =>
                                'Existing booking payment row',

                            'notes' =>
                                $row->reference_note,

                            'currency' =>
                                'GBP',

                            'status' =>
                                'approved',

                            'created_by_name' =>
                                'Booking system',

                            'approved_by_name' =>
                                'Booking system',

                            'approved_at' =>
                                $row->created_at,

                            'voided_at' =>
                                null,

                            'void_reason' =>
                                null,

                            'created_at' =>
                                $row->created_at,

                            'updated_at' =>
                                $row->updated_at,

                            'can_modify' =>
                                false,
                        ];
                    }
                );
        }

        $rows = $manualRows
            ->concat($systemRows)
            ->sortByDesc(
                static fn (array $row): string =>
                    (
                        $row['transaction_date']
                        ?? ''
                    )
                    .' '
                    .(
                        $row['created_at']
                        ?? ''
                    )
            )
            ->values();

        return response()->json([
            'data' => $rows,

            'summary' =>
                $bookingId > 0
                    ? $this->bookingSummary(
                        $bookingId
                    )
                    : $this->globalSummary(),

            'entry_types' => [
                [
                    'value' =>
                        'customer_receipt',

                    'label' =>
                        'Customer Receipt',
                ],
                [
                    'value' =>
                        'customer_refund',

                    'label' =>
                        'Customer Refund',
                ],
                [
                    'value' =>
                        'adjustment_credit',

                    'label' =>
                        'Credit Adjustment',
                ],
                [
                    'value' =>
                        'adjustment_debit',

                    'label' =>
                        'Debit Adjustment',
                ],
            ],

            'payment_methods' =>
                self::PAYMENT_METHODS,

            'permissions' => [
                'can_create' =>
                    $this->canCreate($request),

                'can_approve' =>
                    $this->canApprove($request),

                'can_approve_refunds' =>
                    $this->canApproveRefund($request),
            ],

            'accounting_rule' =>
                'Existing booking payment rows remain '
                .'read-only system receipts. Manual '
                .'transactions do not rewrite existing '
                .'booking or payment records.',

            'refreshed_at' =>
                now('Europe/London')
                    ->toIso8601String(),
        ]);
    }

    public function bookings(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $search = strtolower(
            trim(
                (string) $request->query(
                    'search',
                    ''
                )
            )
        );

        $query = DB::table('bookings')
            ->select([
                'id',
                'booking_no',
                'customer_name',
                'status',
                'total_amount',
                'paid_amount',
                'created_at',
            ]);

        if (
            Schema::hasColumn(
                'bookings',
                'deleted_at'
            )
        ) {
            $query->whereNull('deleted_at');
        }

        if ($search !== '') {
            $query->where(
                function ($builder) use ($search): void {
                    $like = '%'.$search.'%';

                    $builder
                        ->whereRaw(
                            'LOWER(COALESCE(booking_no, "")) LIKE ?',
                            [$like]
                        )
                        ->orWhereRaw(
                            'LOWER(COALESCE(customer_name, "")) LIKE ?',
                            [$like]
                        );
                }
            );
        }

        $rows = $query
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(
                function ($booking): array {
                    $summary =
                        $this->bookingSummary(
                            (int) $booking->id
                        );

                    return [
                        'id' =>
                            (int) $booking->id,

                        'booking_no' =>
                            $booking->booking_no,

                        'customer_name' =>
                            $booking->customer_name,

                        'status' =>
                            $booking->status,

                        'booking_total' =>
                            (float) $booking->total_amount,

                        'stored_paid_amount' =>
                            (float) $booking->paid_amount,

                        'system_receipts' =>
                            $summary['system_receipts'],

                        'approved_manual_credit' =>
                            $summary['approved_manual_credit'],

                        'approved_manual_debit' =>
                            $summary['approved_manual_debit'],

                        'transaction_received' =>
                            $summary['transaction_received'],

                        'transaction_balance' =>
                            $summary['transaction_balance'],

                        'created_at' =>
                            $booking->created_at,
                    ];
                }
            )
            ->values();

        return response()->json([
            'data' => $rows,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canCreate($request),
            403,
            'You cannot create finance transactions.'
        );

        $this->ensureAvailable();

        $data = $request->validate([
            'booking_id' => [
                'required',
                'integer',
                'exists:bookings,id',
            ],

            'entry_type' => [
                'required',
                Rule::in(self::ENTRY_TYPES),
            ],

            'amount' => [
                'required',
                'numeric',
                'gt:0',
                'max:999999999999.99',
            ],

            'transaction_date' => [
                'required',
                'date_format:Y-m-d',
            ],

            'payment_method' => [
                'required',
                Rule::in(self::PAYMENT_METHODS),
            ],

            'reference' => [
                'nullable',
                'string',
                'max:160',
            ],

            'description' => [
                'required',
                'string',
                'max:255',
            ],

            'notes' => [
                'nullable',
                'string',
                'max:2000',
            ],

            'currency' => [
                'nullable',
                Rule::in(['GBP']),
            ],
        ]);

        $bookingId =
            (int) $data['booking_id'];

        $amount =
            round(
                (float) $data['amount'],
                2
            );

        $reference = filled(
            $data['reference']
            ?? null
        )
            ? trim(
                (string) $data['reference']
            )
            : null;

        $description = trim(
            (string) $data['description']
        );

        if ($reference !== null) {
            $duplicateReference =
                DB::table(
                    'finance_booking_transactions'
                )
                    ->where(
                        'booking_id',
                        $bookingId
                    )
                    ->whereRaw(
                        'LOWER(reference) = ?',
                        [
                            strtolower(
                                $reference
                            ),
                        ]
                    )
                    ->exists();

            abort_if(
                $duplicateReference,
                422,
                'This transaction reference already '
                .'exists for the selected booking.'
            );
        }

        if (
            $data['entry_type']
            === 'customer_receipt'
        ) {
            $existingReceipt =
                DB::table(
                    'booking_payment_rows'
                )
                    ->where(
                        'booking_id',
                        $bookingId
                    )
                    ->where(
                        'payment_date',
                        $data['transaction_date']
                    )
                    ->where(
                        'amount',
                        $amount
                    )
                    ->whereRaw(
                        'LOWER(COALESCE(method, "")) = ?',
                        [
                            strtolower(
                                $data['payment_method']
                            ),
                        ]
                    );

            if ($reference !== null) {
                $existingReceipt->where(
                    function ($query) use ($reference): void {
                        $normalized =
                            strtolower($reference);

                        $query
                            ->whereRaw(
                                'LOWER(COALESCE(payment_reference, "")) = ?',
                                [$normalized]
                            )
                            ->orWhereRaw(
                                'LOWER(COALESCE(reference_note, "")) = ?',
                                [$normalized]
                            );
                    }
                );
            }

            abort_if(
                $existingReceipt->exists(),
                422,
                'This receipt already exists in the '
                .'booking payment rows and cannot '
                .'be entered twice.'
            );
        }

        if ($reference === null) {
            $recentDuplicate =
                DB::table(
                    'finance_booking_transactions'
                )
                    ->where(
                        'booking_id',
                        $bookingId
                    )
                    ->where(
                        'entry_type',
                        $data['entry_type']
                    )
                    ->where(
                        'amount',
                        $amount
                    )
                    ->where(
                        'transaction_date',
                        $data['transaction_date']
                    )
                    ->where(
                        'payment_method',
                        $data['payment_method']
                    )
                    ->where(
                        'description',
                        $description
                    )
                    ->where(
                        'created_at',
                        '>=',
                        now()->subMinutes(10)
                    )
                    ->exists();

            abort_if(
                $recentDuplicate,
                422,
                'An identical transaction was created '
                .'during the last ten minutes.'
            );
        }

        $direction = in_array(
            $data['entry_type'],
            [
                'customer_receipt',
                'adjustment_credit',
            ],
            true
        )
            ? 'credit'
            : 'debit';

        $id = DB::transaction(
            function () use (
                $request,
                $data,
                $bookingId,
                $amount,
                $reference,
                $description,
                $direction
            ): int {
                // TASK79: Only active Finance Team user 12.
                $finance12Immediate =
                    (int) ($request->user()?->id ?? 0) === 12
                    && $this->role($request) === 'finance_team'
                    && strcasecmp(
                        (string) ($request->user()?->status ?? ''),
                        'Active'
                    ) === 0;

                // Preserve existing manual Finance refunds.
                // Unlinked refunds must not bypass payment-link checks.
                if ($data['entry_type'] !== 'customer_receipt') {
                    $finance12Immediate = false;
                }

                $id = DB::table(
                    'finance_booking_transactions'
                )->insertGetId([
                    'booking_id' =>
                        $bookingId,

                    'entry_type' =>
                        $data['entry_type'],

                    'direction' =>
                        $direction,

                    'amount' =>
                        $amount,

                    'transaction_date' =>
                        $data['transaction_date'],

                    'payment_method' =>
                        $data['payment_method'],

                    'reference' =>
                        $reference,

                    'description' =>
                        $description,

                    'notes' =>
                        $data['notes']
                        ?? null,

                    'currency' =>
                        $data['currency']
                        ?? 'GBP',

                    'status' =>
                        $finance12Immediate ? 'approved' : 'pending',

                    'approved_by' =>
                        $finance12Immediate ? 12 : null,

                    'approved_at' =>
                        $finance12Immediate ? now() : null,
                    'created_by' =>
                        $request->user()?->id,

                    'created_at' =>
                        now(),

                    'updated_at' =>
                        now(),
                ]);

                $record = (array) DB::table(
                    'finance_booking_transactions'
                )
                    ->where('id', $id)
                    ->first();

                // Preserve existing approved receipt synchronization.
                if (
                    $finance12Immediate
                    && $data['entry_type'] === 'customer_receipt'
                ) {
                    $this->syncCustomerReceiptToBooking(
                        DB::table('finance_booking_transactions')
                            ->where('id', $id)
                            ->first()
                    );
                }

                $this->audit(
                    $request,
                    'finance_booking_transaction.created',
                    $id,
                    null,
                    $record
                );

                return $id;
            }
        );

        return response()->json(
            $this->record($id),
            201
        );
    }

    public function approve(
        Request $request,
        int $id
    ): JsonResponse {
        $this->authorizeFinance($request);

        // Customer refund approval belongs to Finance Team account 12.
        $designatedRefundApprover = $this->canApproveRefund($request);



        $this->ensureAvailable();

        $record = DB::table(
            'finance_booking_transactions'
        )
            ->where('id', $id)
            ->first();

        abort_unless(
            $record,
            404,
            'Finance transaction not found.'
        );

        // Refunds: designated Finance Team user 12 only.
        // All other transactions: original Admin approval rules.
        abort_unless(
            (string) $record->entry_type === 'customer_refund'
                ? $designatedRefundApprover
                : $this->canApprove($request),
            403,
            'Transaction approval is not permitted for this account.'
        );

        abort_if(
            $record->status === 'voided',
            422,
            'A voided transaction cannot be approved.'
        );

        abort_if(
            $record->status === 'approved',
            422,
            'Transaction is already approved.'
        );

        $before = (array) $record;

        DB::transaction(
            function () use (
                  $request,
                  $id,
                  $before,
                  $record
              ): void {
                  if (
                      $record->entry_type
                      === 'customer_receipt'
                  ) {
                      $this->syncCustomerReceiptToBooking(
                          $record
                      );
                  }

                  DB::table(
                      'finance_booking_transactions'
                  )
                    ->where('id', $id)
                    ->update([
                        'status' =>
                            'approved',

                        'approved_by' =>
                            $request->user()?->id,

                        'approved_at' =>
                            now(),

                        'updated_at' =>
                            now(),
                    ]);

                $after = (array) DB::table(
                    'finance_booking_transactions'
                )
                    ->where('id', $id)
                    ->first();

                $this->audit(
                    $request,
                    'finance_booking_transaction.approved',
                    $id,
                    $before,
                    $after
                );
            }
        );

        return response()->json(
            $this->record($id)
        );
    }

    public function void(
        Request $request,
        int $id
    ): JsonResponse {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canApprove($request),
            403,
            'Only Admin or Super Admin can void transactions.'
        );

        $this->ensureAvailable();

        $data = $request->validate([
            'reason' => [
                'required',
                'string',
                'min:5',
                'max:1000',
            ],
        ]);

        $record = DB::table(
            'finance_booking_transactions'
        )
            ->where('id', $id)
            ->first();

        abort_unless(
            $record,
            404,
            'Finance transaction not found.'
        );

        abort_if(
            $record->status === 'voided',
            422,
            'Transaction is already voided.'
        );

        $before = (array) $record;

        DB::transaction(
            function () use (
                $request,
                $data,
                $id,
                $before
            ): void {
                DB::table(
                    'finance_booking_transactions'
                )
                    ->where('id', $id)
                    ->update([
                        'status' =>
                            'voided',

                        'voided_by' =>
                            $request->user()?->id,

                        'voided_at' =>
                            now(),

                        'void_reason' =>
                            trim(
                                $data['reason']
                            ),

                        'updated_at' =>
                            now(),
                    ]);

                $after = (array) DB::table(
                    'finance_booking_transactions'
                )
                    ->where('id', $id)
                    ->first();

                $this->audit(
                    $request,
                    'finance_booking_transaction.voided',
                    $id,
                    $before,
                    $after
                );
            }
        );

        return response()->json(
            $this->record($id)
        );
    }

    /**
     * Approved customer receipts belong to the original
     * booking payment history.
     *
     * An existing payment with the same booking, date,
     * amount and method is reused instead of duplicated.
     */
    private function syncCustomerReceiptToBooking(
        object $record
    ): void {
        $bookingId =
            (int) $record->booking_id;

        $amount =
            round(
                (float) $record->amount,
                2
            );

        $method =
            trim(
                (string) $record->payment_method
            );

        $reference =
            trim(
                (string) (
                    $record->reference
                    ?? ''
                )
            );

        $existingPayment = DB::table(
            'booking_payment_rows'
        )
            ->where(
                'booking_id',
                $bookingId
            )
            ->where(
                'payment_date',
                $record->transaction_date
            )
            ->where(
                'amount',
                $amount
            )
            ->whereRaw(
                'LOWER(COALESCE(method, "")) = ?',
                [
                    strtolower($method),
                ]
            )
            ->exists();

        if (! $existingPayment) {
            DB::table(
                'booking_payment_rows'
            )->insert([
                'booking_id' =>
                    $bookingId,

                'amount' =>
                    $amount,

                'payment_date' =>
                    $record->transaction_date,

                'method' =>
                    $method,

                'payment_reference' =>
                    $reference !== ''
                        ? $reference
                        : null,

                'reference_note' =>
                    filled($record->notes ?? null)
                        ? trim(
                            (string) $record->notes
                        )
                        : trim(
                            (string) (
                                $record->description
                                ?? ''
                            )
                        ),

                'created_at' =>
                    now(),

                'updated_at' =>
                    now(),
            ]);
        }

        $totalPaid = round(
            (float) DB::table(
                'booking_payment_rows'
            )
                ->where(
                    'booking_id',
                    $bookingId
                )
                ->sum('amount'),
            2
        );

        DB::table('bookings')
            ->where(
                'id',
                $bookingId
            )
            ->update([
                'paid_amount' =>
                    $totalPaid,

                'updated_at' =>
                    now(),
            ]);
    }

    // FINANCE_TRANSACTIONS_GLOBAL_SUMMARY_V1
    private function globalSummary(): array
    {
        $bookingBase = DB::table(
            'bookings'
        );

        if (
            Schema::hasColumn(
                'bookings',
                'deleted_at'
            )
        ) {
            $bookingBase->whereNull(
                'deleted_at'
            );
        }

        $bookingTotal = (float) (
            clone $bookingBase
        )->sum(
            'total_amount'
        );

        $storedPaidAmount = (float) (
            clone $bookingBase
        )->sum(
            'paid_amount'
        );

        $systemBase = DB::table(
            'booking_payment_rows as p'
        )
            ->join(
                'bookings as b',
                'b.id',
                '=',
                'p.booking_id'
            );

        if (
            Schema::hasColumn(
                'bookings',
                'deleted_at'
            )
        ) {
            $systemBase->whereNull(
                'b.deleted_at'
            );
        }

        $systemReceipts = (float) (
            clone $systemBase
        )->sum(
            'p.amount'
        );

        $manualBase = DB::table(
            'finance_booking_transactions as t'
        )
            ->join(
                'bookings as b',
                'b.id',
                '=',
                't.booking_id'
            );

        if (
            Schema::hasColumn(
                'bookings',
                'deleted_at'
            )
        ) {
            $manualBase->whereNull(
                'b.deleted_at'
            );
        }

        $manualCredit = (float) (
            clone $manualBase
        )
            ->where(
                't.status',
                'approved'
            )
            ->where(
                't.entry_type',
                'adjustment_credit'
            )
            ->sum(
                't.amount'
            );

        $manualDebit = (float) (
            clone $manualBase
        )
            ->where(
                't.status',
                'approved'
            )
            ->where(
                't.direction',
                'debit'
            )
            ->sum(
                't.amount'
            );

        $pendingManual = (
            clone $manualBase
        )
            ->where(
                't.status',
                'pending'
            )
            ->count();

        $voidedManual = (
            clone $manualBase
        )
            ->where(
                't.status',
                'voided'
            )
            ->count();

        $received =
            $systemReceipts
            + $manualCredit
            - $manualDebit;

        $balance =
            $bookingTotal
            - $received;

        return [
            'booking_id' =>
                null,

            'booking_no' =>
                null,

            'customer_name' =>
                null,

            'booking_total' =>
                round(
                    $bookingTotal,
                    2
                ),

            'stored_paid_amount' =>
                round(
                    $storedPaidAmount,
                    2
                ),

            'system_receipts' =>
                round(
                    $systemReceipts,
                    2
                ),

            'approved_manual_credit' =>
                round(
                    $manualCredit,
                    2
                ),

            'approved_manual_debit' =>
                round(
                    $manualDebit,
                    2
                ),

            'transaction_received' =>
                round(
                    $received,
                    2
                ),

            'transaction_balance' =>
                round(
                    max(
                        0,
                        $balance
                    ),
                    2
                ),

            'overpaid_amount' =>
                round(
                    max(
                        0,
                        -$balance
                    ),
                    2
                ),

            'pending_manual' =>
                $pendingManual,

            'voided_manual' =>
                $voidedManual,
        ];
    }

    private function bookingSummary(
        int $bookingId
    ): array {
        $empty = [
            'booking_id' => null,
            'booking_no' => null,
            'customer_name' => null,
            'booking_total' => 0,
            'stored_paid_amount' => 0,
            'system_receipts' => 0,
            'approved_manual_credit' => 0,
            'approved_manual_debit' => 0,
            'transaction_received' => 0,
            'transaction_balance' => 0,
            'overpaid_amount' => 0,
            'pending_manual' => 0,
            'voided_manual' => 0,
        ];

        if ($bookingId <= 0) {
            return $empty;
        }

        $booking = DB::table('bookings')
            ->where('id', $bookingId)
            ->first([
                'id',
                'booking_no',
                'customer_name',
                'total_amount',
                'paid_amount',
            ]);

        if (! $booking) {
            return [
                ...$empty,
                'booking_id' =>
                    $bookingId,

                'missing' =>
                    true,
            ];
        }

        $systemReceipts = (float) DB::table(
            'booking_payment_rows'
        )
            ->where(
                'booking_id',
                $bookingId
            )
            ->sum('amount');

        $manualBase = DB::table(
            'finance_booking_transactions'
        )
            ->where(
                'booking_id',
                $bookingId
            );

        $manualCredit = (float) (
            clone $manualBase
        )
            ->where(
                'status',
                'approved'
            )
            ->where(
                'entry_type',
                'adjustment_credit'
            )
            ->sum('amount');

        $manualDebit = (float) (
            clone $manualBase
        )
            ->where(
                'status',
                'approved'
            )
            ->where(
                'direction',
                'debit'
            )
            ->sum('amount');

        $received =
            $systemReceipts
            +$manualCredit
            -$manualDebit;

        $bookingTotal =
            (float) $booking->total_amount;

        $balance =
            $bookingTotal
            -$received;

        return [
            'booking_id' =>
                (int) $booking->id,

            'booking_no' =>
                $booking->booking_no,

            'customer_name' =>
                $booking->customer_name,

            'booking_total' =>
                round(
                    $bookingTotal,
                    2
                ),

            'stored_paid_amount' =>
                round(
                    (float) $booking->paid_amount,
                    2
                ),

            'system_receipts' =>
                round(
                    $systemReceipts,
                    2
                ),

            'approved_manual_credit' =>
                round(
                    $manualCredit,
                    2
                ),

            'approved_manual_debit' =>
                round(
                    $manualDebit,
                    2
                ),

            'transaction_received' =>
                round(
                    $received,
                    2
                ),

            'transaction_balance' =>
                round(
                    max(0, $balance),
                    2
                ),

            'overpaid_amount' =>
                round(
                    max(0, -$balance),
                    2
                ),

            'pending_manual' =>
                (clone $manualBase)
                    ->where(
                        'status',
                        'pending'
                    )
                    ->count(),

            'voided_manual' =>
                (clone $manualBase)
                    ->where(
                        'status',
                        'voided'
                    )
                    ->count(),
        ];
    }

    private function record(int $id): array
    {
        $record = DB::table(
            'finance_booking_transactions as t'
        )
            ->join(
                'bookings as b',
                'b.id',
                '=',
                't.booking_id'
            )
            ->leftJoin(
                'users as creator',
                'creator.id',
                '=',
                't.created_by'
            )
            ->leftJoin(
                'users as approver',
                'approver.id',
                '=',
                't.approved_by'
            )
            ->where('t.id', $id)
            ->select([
                't.*',
                'b.booking_no',
                'b.customer_name',
                'b.total_amount as booking_total',
                'b.paid_amount as stored_paid_amount',
                'creator.name as created_by_name',
                'approver.name as approved_by_name',
            ])
            ->first();

        abort_unless(
            $record,
            404,
            'Finance transaction not found.'
        );

        $result = (array) $record;

        $result['source'] =
            'manual';

        $result['source_label'] =
            'Finance transaction';

        $result['entry_type_label'] =
            $this->entryTypeLabel(
                (string) $record->entry_type
            );

        $result['can_modify'] =
            true;

        return $result;
    }

    private function entryTypeLabel(
        string $type
    ): string {
        return [
            'customer_receipt' =>
                'Customer Receipt',

            'customer_refund' =>
                'Customer Refund',

            'adjustment_credit' =>
                'Credit Adjustment',

            'adjustment_debit' =>
                'Debit Adjustment',
        ][$type] ?? $type;
    }

    private function audit(
        Request $request,
        string $action,
        int $id,
        ?array $oldValues,
        array $newValues
    ): void {
        DB::table('audit_logs')->insert([
            'user_id' =>
                $request->user()?->id,

            'action' =>
                $action,

            'auditable_type' =>
                'finance_booking_transactions',

            'auditable_id' =>
                $id,

            'old_values' =>
                $oldValues === null
                    ? null
                    : json_encode(
                        $oldValues,
                        JSON_UNESCAPED_SLASHES
                    ),

            'new_values' =>
                json_encode(
                    $newValues,
                    JSON_UNESCAPED_SLASHES
                ),

            'ip_address' =>
                $request->ip(),

            'user_agent' =>
                substr(
                    (string) $request->userAgent(),
                    0,
                    255
                ),

            'created_at' =>
                now(),

            'updated_at' =>
                now(),
        ]);
    }

    private function ensureAvailable(): void
    {
        abort_unless(
            Schema::hasTable(
                'finance_booking_transactions'
            ),
            503,
            'Booking transactions are not available.'
        );
    }

    private function authorizeFinance(
        Request $request
    ): void {
        abort_unless(
            in_array(
                $this->role($request),
                [
                    'super_admin',
                    'admin',
                    'finance',
                    'finance_team',
                ],
                true
            ),
            403,
            'Finance access is required.'
        );
    }

    private function canCreate(
        Request $request
    ): bool {
        return in_array(
            $this->role($request),
            [
                'super_admin',
                'admin',
                'finance',
                'finance_team',
            ],
            true
        );
    }

    private function canApproveRefund(
        Request $request
    ): bool {
        return (int) ($request->user()?->id ?? 0) === 12
            && \App\Services\RbacService::normalizeRole(
                (string) ($request->user()?->role ?? '')
            ) === 'Finance Team'
            && strcasecmp(
                (string) ($request->user()?->status ?? ''),
                'Active'
            ) === 0;
    }

    private function canApprove(
        Request $request
    ): bool {
        return in_array(
            $this->role($request),
            [
                'super_admin',
                'admin',
            ],
            true
        );
    }

    private function role(
        Request $request
    ): string {
        return strtolower(
            str_replace(
                [
                    '-',
                    ' ',
                ],
                '_',
                trim(
                    (string) (
                        $request->user()?->role
                        ?? ''
                    )
                )
            )
        );
    }
}
