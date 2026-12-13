<?php

namespace App\Http\Controllers;

use App\Services\BookingJournalPaymentSyncService; // BOOKING_JOURNAL_PAYMENT_METHOD_SYNC_V1_20260819

use App\Services\AuditLogger;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FinanceJournalController extends Controller
{
    private const HEAD_TYPES = [
        'asset',
        'liability',
        'equity',
        'income',
        'expense',
        'bank',
        'customer',
        'supplier',
        'other',
    ];

    private const NORMAL_BALANCES = [
        'debit',
        'credit',
    ];

    private const STATUSES = [
        'pending',
        'approved',
        'voided',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {
    }

    public function heads(
        Request $request
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $query = DB::table(
            'finance_transaction_heads'
        );

        if ($request->boolean('active_only')) {
            $query->where(
                'is_active',
                true
            );
        }

        $search = strtolower(
            trim(
                (string) $request->query(
                    'search',
                    ''
                )
            )
        );

        if ($search !== '') {
            $query->whereRaw(
                "LOWER(name) LIKE ?",
                ['%'.$search.'%']
            );
        }

        $rows = $query
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $rows,

            'account_types' =>
                self::HEAD_TYPES,

            'normal_balances' =>
                self::NORMAL_BALANCES,

            'permissions' => [
                'can_manage_heads' =>
                    $this->canApprove($request),

                'can_create_entries' =>
                    true,

                'can_approve_entries' =>
                    $this->canApprove($request),
            ],
        ]);
    }

    public function storeHead(
        Request $request
    ): JsonResponse {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canApprove($request),
            403,
            'Only Admin or Super Admin can create transaction heads.'
        );

        $this->ensureAvailable();

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:190',
            ],

            'code' => [
                'nullable',
                'string',
                'max:40',
            ],

            'account_type' => [
                'required',
                Rule::in(
                    self::HEAD_TYPES
                ),
            ],

            'normal_balance' => [
                'required',
                Rule::in(
                    self::NORMAL_BALANCES
                ),
            ],

            'notes' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        $name = trim(
            $data['name']
        );

        abort_if(
            DB::table(
                'finance_transaction_heads'
            )
                ->whereRaw(
                    'LOWER(name) = ?',
                    [strtolower($name)]
                )
                ->exists(),
            422,
            'A transaction head with this name already exists.'
        );

        $code = filled(
            $data['code']
            ?? null
        )
            ? strtoupper(
                trim(
                    $data['code']
                )
            )
            : null;

        if ($code !== null) {
            abort_if(
                DB::table(
                    'finance_transaction_heads'
                )
                    ->whereRaw(
                        'LOWER(code) = ?',
                        [strtolower($code)]
                    )
                    ->exists(),
                422,
                'A transaction head with this code already exists.'
            );
        }

        $id = DB::table(
            'finance_transaction_heads'
        )->insertGetId([
            'name' =>
                $name,

            'code' =>
                $code,

            'account_type' =>
                $data['account_type'],

            'normal_balance' =>
                $data['normal_balance'],

            'is_active' =>
                true,

            'notes' =>
                filled(
                    $data['notes']
                    ?? null
                )
                    ? trim(
                        $data['notes']
                    )
                    : null,

            'created_by' =>
                $request->user()?->id,

            'updated_by' =>
                $request->user()?->id,

            'created_at' =>
                now(),

            'updated_at' =>
                now(),
        ]);

        $record = (array) DB::table(
            'finance_transaction_heads'
        )
            ->where('id', $id)
            ->first();

        $this->audit->log(
            $request,
            'finance_transaction_head.created',
            'finance_transaction_heads',
            $id,
            null,
            $record
        );

        return response()->json([
            'data' => $record,
            'message' =>
                'Transaction head created successfully.',
        ], 201);
    }

    public function updateHead(
        Request $request,
        int $headId
    ): JsonResponse {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canApprove($request),
            403,
            'Only Admin or Super Admin can update transaction heads.'
        );

        $this->ensureAvailable();

        $head = DB::table(
            'finance_transaction_heads'
        )
            ->where('id', $headId)
            ->first();

        abort_if(
            ! $head,
            404,
            'Transaction head not found.'
        );

        $data = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:190',
            ],

            'code' => [
                'sometimes',
                'nullable',
                'string',
                'max:40',
            ],

            'account_type' => [
                'sometimes',
                'required',
                Rule::in(
                    self::HEAD_TYPES
                ),
            ],

            'normal_balance' => [
                'sometimes',
                'required',
                Rule::in(
                    self::NORMAL_BALANCES
                ),
            ],

            'is_active' => [
                'sometimes',
                'boolean',
            ],

            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        $update = [];

        if (array_key_exists('name', $data)) {
            $name = trim(
                $data['name']
            );

            abort_if(
                DB::table(
                    'finance_transaction_heads'
                )
                    ->where(
                        'id',
                        '!=',
                        $headId
                    )
                    ->whereRaw(
                        'LOWER(name) = ?',
                        [strtolower($name)]
                    )
                    ->exists(),
                422,
                'A transaction head with this name already exists.'
            );

            $update['name'] = $name;
        }

        if (array_key_exists('code', $data)) {
            $code = filled(
                $data['code']
            )
                ? strtoupper(
                    trim(
                        $data['code']
                    )
                )
                : null;

            if ($code !== null) {
                abort_if(
                    DB::table(
                        'finance_transaction_heads'
                    )
                        ->where(
                            'id',
                            '!=',
                            $headId
                        )
                        ->whereRaw(
                            'LOWER(code) = ?',
                            [strtolower($code)]
                        )
                        ->exists(),
                    422,
                    'A transaction head with this code already exists.'
                );
            }

            $update['code'] = $code;
        }

        foreach (
            [
                'account_type',
                'normal_balance',
                'is_active',
            ]
            as $field
        ) {
            if (array_key_exists($field, $data)) {
                $update[$field] =
                    $data[$field];
            }
        }

        if (array_key_exists('notes', $data)) {
            $update['notes'] =
                filled($data['notes'])
                    ? trim($data['notes'])
                    : null;
        }

        $before = (array) $head;

        $update['updated_by'] =
            $request->user()?->id;

        $update['updated_at'] =
            now();

        DB::table(
            'finance_transaction_heads'
        )
            ->where('id', $headId)
            ->update($update);

        $after = (array) DB::table(
            'finance_transaction_heads'
        )
            ->where('id', $headId)
            ->first();

        $this->audit->log(
            $request,
            'finance_transaction_head.updated',
            'finance_transaction_heads',
            $headId,
            $before,
            $after
        );

        return response()->json([
            'data' => $after,
            'message' =>
                'Transaction head updated successfully.',
        ]);
    }

    public function entries(
        Request $request
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $status = strtolower(
            trim(
                (string) $request->query(
                    'status',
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

        $query = DB::table(
            'finance_journal_entries as entry'
        )
            ->leftJoin(
                'bookings as booking',
                'booking.id',
                '=',
                'entry.booking_id'
            )
            ->leftJoin(
                'users as creator',
                'creator.id',
                '=',
                'entry.created_by'
            )
            ->leftJoin(
                'users as approver',
                'approver.id',
                '=',
                'entry.approved_by'
            )
            ->select([
                'entry.*',
                'booking.booking_no',
                'booking.customer_name',
                'creator.name as created_by_name',
                'approver.name as approved_by_name',
            ]);

        if (
            in_array(
                $status,
                self::STATUSES,
                true
            )
        ) {
            $query->where(
                'entry.status',
                $status
            );
        }

        if ($from !== '') {
            $query->whereDate(
                'entry.transaction_date',
                '>=',
                $from
            );
        }

        if ($to !== '') {
            $query->whereDate(
                'entry.transaction_date',
                '<=',
                $to
            );
        }

        if ($search !== '') {
            $like = '%'.$search.'%';

            $query->where(
                function ($builder) use ($like): void {
                    $builder
                        ->whereRaw(
                            "LOWER(COALESCE(entry.entry_no, '')) LIKE ?",
                            [$like]
                        )
                        ->orWhereRaw(
                            "LOWER(COALESCE(entry.reference, '')) LIKE ?",
                            [$like]
                        )
                        ->orWhereRaw(
                            "LOWER(COALESCE(entry.authorization, '')) LIKE ?",
                            [$like]
                        )
                        ->orWhereRaw(
                            "LOWER(COALESCE(entry.description, '')) LIKE ?",
                            [$like]
                        )
                        ->orWhereRaw(
                            "LOWER(COALESCE(booking.booking_no, '')) LIKE ?",
                            [$like]
                        )
                        ->orWhereRaw(
                            "LOWER(COALESCE(booking.customer_name, '')) LIKE ?",
                            [$like]
                        )
                        ->orWhereExists(
                            function ($subquery) use ($like): void {
                                $subquery
                                    ->selectRaw('1')
                                    ->from(
                                        'finance_journal_lines as search_line'
                                    )
                                    ->join(
                                        'finance_transaction_heads as search_head',
                                        'search_head.id',
                                        '=',
                                        'search_line.transaction_head_id'
                                    )
                                    ->whereColumn(
                                        'search_line.journal_entry_id',
                                        'entry.id'
                                    )
                                    ->whereRaw(
                                        "LOWER(search_head.name) LIKE ?",
                                        [$like]
                                    );
                            }
                        );
                }
            );
        }

        // FINANCE_JOURNAL_BOOKING_FILTER_V8_20260813
        $bookingId = max(
            0,
            (int) $request->query(
                'booking_id',
                0
            )
        );

        if ($bookingId > 0) {
            $query->where(
                function ($bookingQuery) use ($bookingId): void {
                    $bookingQuery
                        ->where(
                            'entry.booking_id',
                            $bookingId
                        )
                        ->orWhereExists(
                            function ($lineQuery) use ($bookingId): void {
                                $lineQuery
                                    ->selectRaw('1')
                                    ->from(
                                        'finance_journal_lines as booking_line'
                                    )
                                    ->whereColumn(
                                        'booking_line.journal_entry_id',
                                        'entry.id'
                                    )
                                    ->where(
                                        'booking_line.booking_id',
                                        $bookingId
                                    );
                            }
                        );
                }
            );
        }

        $pagination = $query
            // FINANCE_JOURNAL_VISIBILITY_INTEGRITY_V2
            ->orderByDesc(
                'entry.created_at'
            )
            ->orderByDesc(
                'entry.id'
            )
            ->paginate(
                min(
                    max(
                        (int) $request->query(
                            'per_page',
                            50
                        ),
                        20
                    ),
                    100
                )
            );

        $entryIds = collect(
            $pagination->items()
        )
            ->pluck('id')
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->all();

        $lines = collect();

        if ($entryIds !== []) {
            $lines = DB::table(
                'finance_journal_lines as line'
            )
                ->join(
                    'finance_transaction_heads as head',
                    'head.id',
                    '=',
                    'line.transaction_head_id'
                )
                ->leftJoin(
                    'bookings as booking',
                    'booking.id',
                    '=',
                    'line.booking_id'
                )
                ->whereIn(
                    'line.journal_entry_id',
                    $entryIds
                )
                ->select([
                    'line.*',
                    'head.name as transaction_head_name',
                    'head.account_type',
                    'booking.booking_no',
                    'booking.customer_name',
                ])
                ->orderBy(
                    'line.journal_entry_id'
                )
                ->orderBy(
                    'line.line_no'
                )
                ->get()
                ->groupBy(
                    'journal_entry_id'
                );
        }

        $rows = collect(
            $pagination->items()
        )
            ->map(
                function ($entry) use ($lines): array {
                    $record = (array) $entry;

                    $record['lines'] =
                        $lines
                            ->get(
                                $entry->id,
                                collect()
                            )
                            ->map(
                                static fn ($line): array =>
                                    (array) $line
                            )
                            ->values()
                            ->all();

                    return $record;
                }
            )
            ->values();

        $summary = [
            'entries' =>
                DB::table(
                    'finance_journal_entries'
                )->count(),

            'pending' =>
                DB::table(
                    'finance_journal_entries'
                )
                    ->where(
                        'status',
                        'pending'
                    )
                    ->count(),

            'approved' =>
                DB::table(
                    'finance_journal_entries'
                )
                    ->where(
                        'status',
                        'approved'
                    )
                    ->count(),

            'voided' =>
                DB::table(
                    'finance_journal_entries'
                )
                    ->where(
                        'status',
                        'voided'
                    )
                    ->count(),

            'approved_debit' =>
                round(
                    (float) DB::table(
                        'finance_journal_entries'
                    )
                        ->where(
                            'status',
                            'approved'
                        )
                        ->sum(
                            'total_debit'
                        ),
                    2
                ),

            'approved_credit' =>
                round(
                    (float) DB::table(
                        'finance_journal_entries'
                    )
                        ->where(
                            'status',
                            'approved'
                        )
                        ->sum(
                            'total_credit'
                        ),
                    2
                ),
        ];

        return response()->json([
            'data' => $rows,

            'summary' => $summary,

            'meta' => [
                'current_page' =>
                    $pagination->currentPage(),

                'last_page' =>
                    $pagination->lastPage(),

                'per_page' =>
                    $pagination->perPage(),

                'total' =>
                    $pagination->total(),
            ],

            'permissions' => [
                'can_create' => true,

                // FINANCE_JOURNAL_APPROVED_EDIT_CREATED_DATE_V4
                'can_edit' =>
                    $this->canApproveEntries($request),

                'can_approve' =>
                    $this->canApproveEntries($request),
            ],

            'accounting_rule' =>
                'Journal entries are separate from booking receipts, '
                .'bank statement imports and existing booking transactions. '
                .'They are not included in current finance totals until '
                .'a dedicated journal reporting integration is approved.',
        ]);
    }

    // FINANCE_JOURNAL_BOOKING_HISTORY_V6_20260813
    public function bookingEntries(
        Request $request,
        int $bookingId
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $booking = DB::table('bookings')
            ->where('id', $bookingId)
            ->first([
                'id',
                'booking_no',
                'customer_name',
                'status',
            ]);

        abort_if(
            ! $booking,
            404,
            'Booking was not found.'
        );

        $entries = DB::table(
            'finance_journal_entries as entry'
        )
            ->where(
                function ($query) use ($bookingId): void {
                    $query
                        ->where(
                            'entry.booking_id',
                            $bookingId
                        )
                        ->orWhereExists(
                            function ($lines) use ($bookingId): void {
                                $lines
                                    ->selectRaw('1')
                                    ->from(
                                        'finance_journal_lines as booking_line'
                                    )
                                    ->whereColumn(
                                        'booking_line.journal_entry_id',
                                        'entry.id'
                                    )
                                    ->where(
                                        'booking_line.booking_id',
                                        $bookingId
                                    );
                            }
                        );
                }
            )
            ->orderByDesc(
                'entry.transaction_date'
            )
            ->orderByDesc(
                'entry.id'
            )
            ->limit(500)
            ->get([
                'entry.*',
            ]);

        $entryIds = $entries
            ->pluck('id')
            ->map(
                static fn ($id): int =>
                    (int) $id
            )
            ->values()
            ->all();

        $lines = collect();

        if ($entryIds !== []) {
            $lines = DB::table(
                'finance_journal_lines as line'
            )
                ->join(
                    'finance_transaction_heads as head',
                    'head.id',
                    '=',
                    'line.transaction_head_id'
                )
                ->leftJoin(
                    'bookings as booking',
                    'booking.id',
                    '=',
                    'line.booking_id'
                )
                ->whereIn(
                    'line.journal_entry_id',
                    $entryIds
                )
                ->select([
                    'line.*',

                    'head.name as transaction_head_name',
                    'head.account_type',

                    'booking.booking_no',
                    'booking.customer_name',
                ])
                ->orderBy(
                    'line.journal_entry_id'
                )
                ->orderBy(
                    'line.line_no'
                )
                ->get()
                ->groupBy(
                    'journal_entry_id'
                );
        }

        $rows = $entries
            ->map(
                static function ($entry) use ($lines): array {
                    $record =
                        (array) $entry;

                    $record['lines'] =
                        $lines
                            ->get(
                                $entry->id,
                                collect()
                            )
                            ->map(
                                static fn ($line): array =>
                                    (array) $line
                            )
                            ->values()
                            ->all();

                    return $record;
                }
            )
            ->values();

        return response()->json([
            'booking' => [
                'id' =>
                    (int) $booking->id,

                'booking_no' =>
                    $booking->booking_no,

                'customer_name' =>
                    $booking->customer_name,

                'status' =>
                    $booking->status,
            ],

            'data' =>
                $rows,

            'count' =>
                $rows->count(),
        ]);
    }


    public function storeEntry(
        Request $request
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $data = $request->validate([
            'transaction_date' => [
                'required',
                'date_format:Y-m-d',
            ],

            'reference' => [
                'nullable',
                'string',
                'max:190',
            ],

            'authorization' => [
                'required',
                'string',
                'max:190',
            ],

            'description' => [
                'required',
                'string',
                'max:5000',
            ],

            'sync_booking_payment' => [
                'sometimes',
                'boolean',
            ],

            'lines' => [
                'required',
                'array',
                'min:2',
                'max:50',
            ],

            'lines.*.side' => [
                'required',
                Rule::in([
                    'debit',
                    'credit',
                ]),
            ],

            'lines.*.transaction_head_id' => [
                'required',
                'integer',
                'exists:finance_transaction_heads,id',
            ],

            'lines.*.booking_id' => [
                'nullable',
                'integer',
                'exists:bookings,id',
            ],

            'lines.*.booking_reference' => [
                'nullable',
                'string',
                'max:160',
            ],

            'lines.*.amount' => [
                'required',
                'numeric',
                'gt:0',
                'max:999999999999.99',
            ],

            'lines.*.memo' => [
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        $headIds = collect(
            $data['lines']
        )
            ->pluck(
                'transaction_head_id'
            )
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->unique()
            ->values();

        $heads = DB::table(
            'finance_transaction_heads'
        )
            ->whereIn(
                'id',
                $headIds
            )
            ->get()
            ->keyBy('id');

        abort_if(
            $heads->count()
                !== $headIds->count(),
            422,
            'One or more transaction heads were not found.'
        );

        foreach ($heads as $head) {
            abort_unless(
                (bool) $head->is_active,
                422,
                'Inactive transaction heads cannot be used.'
            );
        }

        $preparedLines = [];
        $debitCents = 0;
        $creditCents = 0;
        $bookingIds = [];

        foreach (
            $data['lines']
            as $index => $line
        ) {
            $amountCents =
                $this->moneyToCents(
                    $line['amount']
                );

            abort_if(
                $amountCents <= 0,
                422,
                'Every journal line must have a positive amount.'
            );

            [
                $bookingId,
                $bookingReference,
            ] = $this->resolveBooking(
                $line['booking_id']
                    ?? null,
                $line['booking_reference']
                    ?? null
            );

            if ($bookingId !== null) {
                $bookingIds[] =
                    $bookingId;
            }

            if ($line['side'] === 'debit') {
                $debitCents +=
                    $amountCents;
            } else {
                $creditCents +=
                    $amountCents;
            }

            $preparedLines[] = [
                'line_no' =>
                    $index + 1,

                'side' =>
                    $line['side'],

                'transaction_head_id' =>
                    (int) $line[
                        'transaction_head_id'
                    ],

                'booking_id' =>
                    $bookingId,

                'booking_reference' =>
                    $bookingReference,

                'amount' =>
                    $amountCents / 100,

                'memo' =>
                    filled(
                        $line['memo']
                        ?? null
                    )
                        ? trim(
                            $line['memo']
                        )
                        : null,
            ];
        }

        abort_if(
            $debitCents <= 0
            || $creditCents <= 0,
            422,
            'At least one Debit line and one Credit line are required.'
        );

        abort_if(
            $debitCents !== $creditCents,
            422,
            'Total Debit and Total Credit must be exactly equal.'
        );

        $debitHeadIds = collect(
            $preparedLines
        )
            ->where(
                'side',
                'debit'
            )
            ->pluck(
                'transaction_head_id'
            )
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->unique();

        $creditHeadIds = collect(
            $preparedLines
        )
            ->where(
                'side',
                'credit'
            )
            ->pluck(
                'transaction_head_id'
            )
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->unique();

        abort_if(
            $debitHeadIds
                ->intersect(
                    $creditHeadIds
                )
                ->isNotEmpty(),
            422,
            'The same Transaction Head cannot be used on both Debit and Credit sides. Select a different counterpart head.'
        );

        $uniqueBookingIds = array_values(
            array_unique(
                $bookingIds
            )
        );

        $mainBookingId =
            count($uniqueBookingIds) === 1
                ? $uniqueBookingIds[0]
                : null;

        $result = DB::transaction(
            function () use (
                $request,
                $data,
                $preparedLines,
                $debitCents,
                $creditCents,
                $mainBookingId
            ): array {
                $entryId = DB::table(
                    'finance_journal_entries'
                )->insertGetId([
                    'entry_no' =>
                        null,

                    'transaction_date' =>
                        $data['transaction_date'],

                    'booking_id' =>
                        $mainBookingId,

                    'reference' =>
                        filled(
                            $data['reference']
                            ?? null
                        )
                            ? trim(
                                $data['reference']
                            )
                            : null,

                    'authorization' =>
                        trim(
                            $data['authorization']
                        ),

                    'description' =>
                        trim(
                            $data['description']
                        ),

                    'total_debit' =>
                        $debitCents / 100,

                    'total_credit' =>
                        $creditCents / 100,

                    'currency' =>
                        'GBP',

                    // FINANCE_JOURNAL_AUTO_APPROVAL_V5B
                    'status' =>
                        'approved',

                    'created_by' =>
                        $request->user()?->id,

                    'approved_by' =>
                        $request->user()?->id,

                    'approved_at' =>
                        now(),

                    'created_at' =>
                        now(),

                    'updated_at' =>
                        now(),
                ]);

                $entryNo =
                    'JRN-'
                    .str_pad(
                        (string) $entryId,
                        7,
                        '0',
                        STR_PAD_LEFT
                    );

                DB::table(
                    'finance_journal_entries'
                )
                    ->where(
                        'id',
                        $entryId
                    )
                    ->update([
                        'entry_no' =>
                            $entryNo,

                        'updated_at' =>
                            now(),
                    ]);

                $timestamp = now();

                DB::table(
                    'finance_journal_lines'
                )->insert(
                    array_map(
                        static function (
                            array $line
                        ) use (
                            $entryId,
                            $timestamp
                        ): array {
                            return [
                                ...$line,

                                'journal_entry_id' =>
                                    $entryId,

                                'created_at' =>
                                    $timestamp,

                                'updated_at' =>
                                    $timestamp,
                            ];
                        },
                        $preparedLines
                    )
                );

                return [
                    'entry_id' =>
                        $entryId,

                    'entry_no' =>
                        $entryNo,
                ];
            }
        );

        $record = (array) DB::table(
            'finance_journal_entries'
        )
            ->where(
                'id',
                $result['entry_id']
            )
            ->first();

        $record['lines'] =
            DB::table(
                'finance_journal_lines'
            )
                ->where(
                    'journal_entry_id',
                    $result['entry_id']
                )
                ->orderBy(
                    'line_no'
                )
                ->get()
                ->map(
                    static fn ($line): array =>
                        (array) $line
                )
                ->all();

        $this->audit->log(
            $request,
            'finance_journal_entry.created',
            'finance_journal_entries',
            $result['entry_id'],
            null,
            $record
        );

        $paymentSync = null;

        if ($request->boolean('sync_booking_payment')) {
            $paymentSync = app(
                BookingJournalPaymentSyncService::class
            )->sync((int) $result['entry_id']);
        }

        return response()->json([
            'data' => $record,

            'booking_payment_sync' =>
                $paymentSync,

            'message' =>
                $result['entry_no']
                .' created and approved automatically.'
                . (
                    ($paymentSync['synced'] ?? false)
                        ? ' Payment Method added automatically.'
                        : ''
                ),
        ], 201);
    }

    public function updateEntry(
        Request $request,
        int $entryId
    ): JsonResponse {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canApproveEntries($request),
            403,
            'Finance Team edit permission is required.'
        );

        $this->ensureAvailable();

        // FINANCE_JOURNAL_APPROVED_EDIT_CREATED_DATE_V4
        $data = $request->validate([
            'transaction_date' => [
                'required',
                'date_format:Y-m-d',
            ],

            'reference' => [
                'nullable',
                'string',
                'max:190',
            ],

            'authorization' => [
                'required',
                'string',
                'max:190',
            ],

            'description' => [
                'required',
                'string',
                'max:5000',
            ],

            'sync_booking_payment' => [
                'sometimes',
                'boolean',
            ],

            'lines' => [
                'required',
                'array',
                'min:2',
                'max:50',
            ],

            'lines.*.side' => [
                'required',
                Rule::in([
                    'debit',
                    'credit',
                ]),
            ],

            'lines.*.transaction_head_id' => [
                'required',
                'integer',
                'exists:finance_transaction_heads,id',
            ],

            'lines.*.booking_id' => [
                'nullable',
                'integer',
                'exists:bookings,id',
            ],

            'lines.*.booking_reference' => [
                'nullable',
                'string',
                'max:160',
            ],

            'lines.*.amount' => [
                'required',
                'numeric',
                'gt:0',
                'max:999999999999.99',
            ],

            'lines.*.memo' => [
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        $headIds = collect(
            $data['lines']
        )
            ->pluck('transaction_head_id')
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->unique()
            ->values();

        $heads = DB::table(
            'finance_transaction_heads'
        )
            ->whereIn(
                'id',
                $headIds
            )
            ->get()
            ->keyBy('id');

        abort_if(
            $heads->count() !== $headIds->count(),
            422,
            'One or more transaction heads were not found.'
        );

        foreach ($heads as $head) {
            abort_unless(
                (bool) $head->is_active,
                422,
                'Inactive transaction heads cannot be used.'
            );
        }

        $preparedLines = [];
        $debitCents = 0;
        $creditCents = 0;
        $bookingIds = [];

        foreach (
            $data['lines']
            as $index => $line
        ) {
            $amountCents =
                $this->moneyToCents(
                    $line['amount']
                );

            abort_if(
                $amountCents <= 0,
                422,
                'Every journal line must have a positive amount.'
            );

            [
                $bookingId,
                $bookingReference,
            ] = $this->resolveBooking(
                $line['booking_id']
                    ?? null,
                $line['booking_reference']
                    ?? null
            );

            if ($bookingId !== null) {
                $bookingIds[] =
                    $bookingId;
            }

            if ($line['side'] === 'debit') {
                $debitCents +=
                    $amountCents;
            } else {
                $creditCents +=
                    $amountCents;
            }

            $preparedLines[] = [
                'line_no' =>
                    $index + 1,

                'side' =>
                    $line['side'],

                'transaction_head_id' =>
                    (int) $line[
                        'transaction_head_id'
                    ],

                'booking_id' =>
                    $bookingId,

                'booking_reference' =>
                    $bookingReference,

                'amount' =>
                    $amountCents / 100,

                'memo' =>
                    filled(
                        $line['memo']
                        ?? null
                    )
                        ? trim(
                            $line['memo']
                        )
                        : null,
            ];
        }

        abort_if(
            $debitCents <= 0
            || $creditCents <= 0,
            422,
            'At least one Debit and one Credit line are required.'
        );

        abort_if(
            $debitCents !== $creditCents,
            422,
            'Total Debit and Total Credit must be exactly equal.'
        );

        $debitHeadIds = collect(
            $preparedLines
        )
            ->where(
                'side',
                'debit'
            )
            ->pluck(
                'transaction_head_id'
            )
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->unique();

        $creditHeadIds = collect(
            $preparedLines
        )
            ->where(
                'side',
                'credit'
            )
            ->pluck(
                'transaction_head_id'
            )
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->unique();

        abort_if(
            $debitHeadIds
                ->intersect(
                    $creditHeadIds
                )
                ->isNotEmpty(),
            422,
            'The same Transaction Head cannot be used on both Debit and Credit sides. Select a different counterpart head.'
        );

        $uniqueBookingIds = array_values(
            array_unique(
                $bookingIds
            )
        );

        $mainBookingId =
            count($uniqueBookingIds) === 1
                ? $uniqueBookingIds[0]
                : null;

        $result = DB::transaction(
            function () use (
                $request,
                $entryId,
                $data,
                $preparedLines,
                $debitCents,
                $creditCents,
                $mainBookingId
            ): array {
                $entry = DB::table(
                    'finance_journal_entries'
                )
                    ->where(
                        'id',
                        $entryId
                    )
                    ->lockForUpdate()
                    ->first();

                abort_if(
                    ! $entry,
                    404,
                    'Journal entry not found.'
                );

                abort_unless(
                    in_array(
                        $entry->status,
                        [
                            'pending',
                            'approved',
                        ],
                        true
                    ),
                    422,
                    'Only Pending or Approved entries can be edited.'
                );

                $beforeEntry =
                    (array) $entry;

                $beforeLines =
                    DB::table(
                        'finance_journal_lines'
                    )
                        ->where(
                            'journal_entry_id',
                            $entryId
                        )
                        ->orderBy('line_no')
                        ->get()
                        ->map(
                            static fn ($line): array =>
                                (array) $line
                        )
                        ->values()
                        ->all();

                $timestamp = now();

                DB::table(
                    'finance_journal_entries'
                )
                    ->where(
                        'id',
                        $entryId
                    )
                    ->update([
                        'transaction_date' =>
                            $data['transaction_date'],

                        'booking_id' =>
                            $mainBookingId,

                        'reference' =>
                            filled(
                                $data['reference']
                                ?? null
                            )
                                ? trim(
                                    $data['reference']
                                )
                                : null,

                        'authorization' =>
                            trim(
                                $data['authorization']
                            ),

                        'description' =>
                            trim(
                                $data['description']
                            ),

                        'total_debit' =>
                            $debitCents / 100,

                        'total_credit' =>
                            $creditCents / 100,

                        'status' =>
                            'approved',

                        'approved_by' =>
                            $request->user()?->id,

                        'approved_at' =>
                            $timestamp,

                        'updated_at' =>
                            $timestamp,
                    ]);

                DB::table(
                    'finance_journal_lines'
                )
                    ->where(
                        'journal_entry_id',
                        $entryId
                    )
                    ->delete();

                DB::table(
                    'finance_journal_lines'
                )
                    ->insert(
                        array_map(
                            static function (
                                array $line
                            ) use (
                                $entryId,
                                $timestamp
                            ): array {
                                return [
                                    ...$line,

                                    'journal_entry_id' =>
                                        $entryId,

                                    'created_at' =>
                                        $timestamp,

                                    'updated_at' =>
                                        $timestamp,
                                ];
                            },
                            $preparedLines
                        )
                    );

                $afterEntry =
                    (array) DB::table(
                        'finance_journal_entries'
                    )
                        ->where(
                            'id',
                            $entryId
                        )
                        ->first();

                $afterLines =
                    DB::table(
                        'finance_journal_lines'
                    )
                        ->where(
                            'journal_entry_id',
                            $entryId
                        )
                        ->orderBy('line_no')
                        ->get()
                        ->map(
                            static fn ($line): array =>
                                (array) $line
                        )
                        ->values()
                        ->all();

                return [
                    'before' => [
                        'entry' =>
                            $beforeEntry,

                        'lines' =>
                            $beforeLines,
                    ],

                    'after' => [
                        'entry' =>
                            $afterEntry,

                        'lines' =>
                            $afterLines,
                    ],
                ];
            }
        );

        $this->audit->log(
            $request,
            'finance_journal_entry.updated',
            'finance_journal_entries',
            $entryId,
            $result['before'],
            $result['after']
        );

        $response =
            $result['after']['entry'];

        $response['lines'] =
            $result['after']['lines'];

        $paymentSync = null;
        $paymentSyncService = app(
            BookingJournalPaymentSyncService::class
        );

        if (
            $request->boolean('sync_booking_payment')
            || $paymentSyncService->hasLinkedPayment($entryId)
        ) {
            $paymentSync =
                $paymentSyncService->sync($entryId);
        }

        return response()->json([
            'data' =>
                $response,

            'booking_payment_sync' =>
                $paymentSync,

            'message' =>
                $response['entry_no']
                .' updated successfully. '
                .'Original creation details were preserved and approval was refreshed.'
                . (
                    ($paymentSync['synced'] ?? false)
                        ? ' Payment Method updated automatically.'
                        : ''
                ),
        ]);
    }

    public function approve(
        Request $request,
        int $entryId
    ): JsonResponse {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canApproveEntries($request),
            403,
            'Finance Team approval permission is required.'
        );

        $this->ensureAvailable();

        $entry = DB::table(
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
            ->first();

        abort_if(
            ! $entry,
            404,
            'Journal entry not found.'
        );

        abort_if(
            $entry->status === 'voided',
            422,
            'A voided journal entry cannot be approved.'
        );

        abort_if(
            $entry->status === 'approved',
            422,
            'Journal entry is already approved.'
        );

        $before = (array) $entry;

        DB::table(
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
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
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
            ->first();

        $this->audit->log(
            $request,
            'finance_journal_entry.approved',
            'finance_journal_entries',
            $entryId,
            $before,
            $after
        );

        return response()->json([
            'data' => $after,
            'message' =>
                'Journal entry approved successfully.',
        ]);
    }

    // FINANCE_JOURNAL_DELETE_V3
    public function deleteEntry(
        Request $request,
        int $entryId
    ): JsonResponse {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canApproveEntries($request),
            403,
            'Finance Team delete permission is required.'
        );

        $this->ensureAvailable();

        $result = DB::transaction(
            function () use (
                $request,
                $entryId
            ): array {
                $entry = DB::table(
                    'finance_journal_entries'
                )
                    ->where(
                        'id',
                        $entryId
                    )
                    ->lockForUpdate()
                    ->first();

                abort_if(
                    ! $entry,
                    404,
                    'Journal entry not found.'
                );

                $lines = DB::table(
                    'finance_journal_lines'
                )
                    ->where(
                        'journal_entry_id',
                        $entryId
                    )
                    ->orderBy(
                        'line_no'
                    )
                    ->get()
                    ->map(
                        static fn ($line): array =>
                            (array) $line
                    )
                    ->values()
                    ->all();

                $snapshot = [
                    'entry' =>
                        (array) $entry,

                    'lines' =>
                        $lines,
                ];

                /*
                 * Keep the complete original journal
                 * snapshot in the CRM audit trail.
                 */
                $this->audit->log(
                    $request,
                    'finance_journal_entry.deleted',
                    'finance_journal_entries',
                    $entryId,
                    $snapshot,
                    null
                );

                app(
                    BookingJournalPaymentSyncService::class
                )->remove($entryId);

                DB::table(
                    'finance_journal_lines'
                )
                    ->where(
                        'journal_entry_id',
                        $entryId
                    )
                    ->delete();

                $deleted = DB::table(
                    'finance_journal_entries'
                )
                    ->where(
                        'id',
                        $entryId
                    )
                    ->delete();

                abort_unless(
                    $deleted === 1,
                    409,
                    'Journal entry could not be deleted.'
                );

                return [
                    'entry_no' =>
                        $entry->entry_no,

                    'deleted_lines' =>
                        count($lines),
                ];
            }
        );

        return response()->json([
            'message' =>
                $result['entry_no']
                .' permanently deleted.',

            'deleted_lines' =>
                $result['deleted_lines'],
        ]);
    }


    public function void(
        Request $request,
        int $entryId
    ): JsonResponse {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canApprove($request),
            403,
            'Only Admin or Super Admin can void journal entries.'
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

        $entry = DB::table(
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
            ->first();

        abort_if(
            ! $entry,
            404,
            'Journal entry not found.'
        );

        abort_if(
            $entry->status === 'voided',
            422,
            'Journal entry is already voided.'
        );

        $before = (array) $entry;

        DB::table(
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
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
            'finance_journal_entries'
        )
            ->where(
                'id',
                $entryId
            )
            ->first();

        $this->audit->log(
            $request,
            'finance_journal_entry.voided',
            'finance_journal_entries',
            $entryId,
            $before,
            $after
        );

        return response()->json([
            'data' => $after,
            'message' =>
                'Journal entry voided. '
                .'Its audit history has been preserved.',
        ]);
    }

    private function resolveBooking(
        mixed $bookingId,
        mixed $bookingReference
    ): array {
        if (filled($bookingId)) {
            $booking = DB::table(
                'bookings'
            )
                ->where(
                    'id',
                    (int) $bookingId
                )
                ->first();

            abort_if(
                ! $booking,
                422,
                'Selected booking was not found.'
            );

            return [
                (int) $booking->id,

                (string) (
                    $booking->booking_no
                    ?? $booking->id
                ),
            ];
        }

        $reference = trim(
            (string) (
                $bookingReference
                ?? ''
            )
        );

        if ($reference === '') {
            return [
                null,
                null,
            ];
        }

        $query = DB::table(
            'bookings'
        )
            ->where(
                'booking_no',
                $reference
            );

        if (ctype_digit($reference)) {
            $query->orWhere(
                'id',
                (int) $reference
            );
        }

        $booking = $query->first();

        if (! $booking) {
            return [
                null,
                $reference,
            ];
        }

        return [
            (int) $booking->id,

            (string) (
                $booking->booking_no
                ?? $reference
            ),
        ];
    }

    private function moneyToCents(
        mixed $value
    ): int {
        return (int) round(
            (float) $value * 100
        );
    }

    private function authorizeFinance(
        Request $request
    ): void {
        abort_unless(
            in_array(
                RbacService::normalizeRole(
                    $request->user()?->role
                ),
                [
                    'Super Admin',
                    'Admin',
                    'Finance',
                    'Finance Team',
                ],
                true
            ),
            403,
            'Finance panel access required.'
        );
    }

    // FINANCE_JOURNAL_FINANCE_APPROVAL_VIEW_V3
    private function canApproveEntries(
        Request $request
    ): bool {
        return in_array(
            RbacService::normalizeRole(
                $request->user()?->role
            ),
            [
                'Super Admin',
                'Admin',
                'Finance',
                'Finance Team',
            ],
            true
        );
    }

    private function canApprove(
        Request $request
    ): bool {
        return in_array(
            RbacService::normalizeRole(
                $request->user()?->role
            ),
            [
                'Super Admin',
                'Admin',
            ],
            true
        );
    }

    private function ensureAvailable(): void
    {
        abort_unless(
            DB::getSchemaBuilder()->hasTable(
                'finance_transaction_heads'
            )
            && DB::getSchemaBuilder()->hasTable(
                'finance_journal_entries'
            )
            && DB::getSchemaBuilder()->hasTable(
                'finance_journal_lines'
            ),
            503,
            'Double-entry finance migration has not been applied.'
        );
    }
}
