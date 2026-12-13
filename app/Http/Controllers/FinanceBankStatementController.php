<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\RbacService;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

class FinanceBankStatementController extends Controller
{
    private const STATUSES = [
        'unmatched',
        'matched',
        'ignored',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(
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
            'finance_bank_transactions as transaction'
        )
            ->join(
                'finance_bank_statement_imports as import',
                'import.id',
                '=',
                'transaction.import_id'
            )
            ->leftJoin(
                'users as matched_user',
                'matched_user.id',
                '=',
                'transaction.matched_by'
            )
            ->select([
                'transaction.*',
                'import.original_filename',
                'import.bank_name',
                'import.account_name',
                'import.account_last4',
                'import.created_at as imported_at',
                'matched_user.name as matched_by_name',
            ]);

        if (
            in_array(
                $status,
                self::STATUSES,
                true
            )
        ) {
            $query->where(
                'transaction.status',
                $status
            );
        }

        if ($from !== '') {
            $query->whereDate(
                'transaction.transaction_date',
                '>=',
                $from
            );
        }

        if ($to !== '') {
            $query->whereDate(
                'transaction.transaction_date',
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
                            'LOWER(COALESCE(transaction.description, "")) LIKE ?',
                            [$like]
                        )
                        ->orWhereRaw(
                            'LOWER(COALESCE(transaction.reference, "")) LIKE ?',
                            [$like]
                        )
                        ->orWhereRaw(
                            'LOWER(COALESCE(import.original_filename, "")) LIKE ?',
                            [$like]
                        )
                        ->orWhereRaw(
                            'LOWER(COALESCE(import.bank_name, "")) LIKE ?',
                            [$like]
                        );
                }
            );
        }

        $pagination = $query
            ->orderByDesc(
                'transaction.transaction_date'
            )
            ->orderByDesc(
                'transaction.id'
            )
            ->paginate(
                min(
                    max(
                        (int) $request->query(
                            'per_page',
                            100
                        ),
                        20
                    ),
                    200
                )
            );

        $rows = $pagination
            ->getCollection()
            ->map(
                function ($row): array {
                    $record = (array) $row;

                    $record['suggestions'] =
                        $row->status === 'unmatched'
                            ? $this->suggestionsFor(
                                $row
                            )
                            : [];

                    return $record;
                }
            )
            ->values();

        $summaryBase = DB::table(
            'finance_bank_transactions'
        );

        $summary = [
            'total_rows' =>
                (clone $summaryBase)->count(),

            'unmatched_rows' =>
                (clone $summaryBase)
                    ->where(
                        'status',
                        'unmatched'
                    )
                    ->count(),

            'matched_rows' =>
                (clone $summaryBase)
                    ->where(
                        'status',
                        'matched'
                    )
                    ->count(),

            'ignored_rows' =>
                (clone $summaryBase)
                    ->where(
                        'status',
                        'ignored'
                    )
                    ->count(),

            'total_money_in' =>
                round(
                    (float) (
                        clone $summaryBase
                    )->sum('money_in'),
                    2
                ),

            'total_money_out' =>
                round(
                    (float) (
                        clone $summaryBase
                    )->sum('money_out'),
                    2
                ),

            'imports' =>
                DB::table(
                    'finance_bank_statement_imports'
                )->count(),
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
                'can_upload' => true,
                'can_match' => true,
                'can_ignore' => true,
            ],

            'accounting_rule' =>
                'Imported bank rows are reconciliation evidence only. '
                .'They are not added to booking receipts or finance '
                .'ledger totals unless an authorised CRM transaction '
                .'already exists separately.',

            'refreshed_at' =>
                now('Europe/London')
                    ->toIso8601String(),
        ]);
    }

    public function upload(
        Request $request
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $data = $request->validate([
            'statement' => [
                'required',
                'file',
                'max:10240',
                'extensions:csv,xlsx,ods',
            ],

            'bank_name' => [
                'nullable',
                'string',
                'max:160',
            ],

            'account_name' => [
                'nullable',
                'string',
                'max:160',
            ],

            'account_last4' => [
                'nullable',
                'digits:4',
            ],
        ]);

        $file = $data['statement'];

        $checksum = hash_file(
            'sha256',
            $file->getRealPath()
        );

        abort_if(
            DB::table(
                'finance_bank_statement_imports'
            )
                ->where(
                    'checksum',
                    $checksum
                )
                ->exists(),
            422,
            'This exact bank statement file has already been imported.'
        );

        $extension = strtolower(
            $file->getClientOriginalExtension()
        );

        $storedName =
            Str::uuid()->toString()
            .'.'
            .$extension;

        $directory =
            'finance/bank-statements/'
            .now('Europe/London')->format(
                'Y/m'
            );

        $storedPath = $file->storeAs(
            $directory,
            $storedName,
            'local'
        );

        abort_unless(
            filled($storedPath),
            500,
            'The bank statement could not be stored.'
        );

        $absolutePath = Storage::disk(
            'local'
        )->path($storedPath);

        try {
            $sourceRows = $this->readRows(
                $absolutePath,
                $extension
            );

            [
                $headerIndex,
                $headerMap,
            ] = $this->detectHeader(
                $sourceRows
            );

            $prepared = [];

            foreach (
                array_slice(
                    $sourceRows,
                    $headerIndex + 1
                )
                as $offset => $row
            ) {
                $parsed = $this->parseRow(
                    $row,
                    $headerMap,
                    $headerIndex + $offset + 2
                );

                if ($parsed !== null) {
                    $prepared[] = $parsed;
                }

                abort_if(
                    count($prepared) > 20000,
                    422,
                    'A maximum of 20,000 bank transactions can be imported at once.'
                );
            }

            abort_if(
                $prepared === [],
                422,
                'No usable bank transactions were found. '
                .'Required columns are Date Description and '
                .'Money In Money Out or Amount.'
            );

            $existingFingerprints = collect();

            foreach (
                array_chunk(
                    array_column(
                        $prepared,
                        'fingerprint'
                    ),
                    500
                )
                as $fingerprintChunk
            ) {
                $existingFingerprints =
                    $existingFingerprints->merge(
                        DB::table(
                            'finance_bank_transactions'
                        )
                            ->whereIn(
                                'fingerprint',
                                $fingerprintChunk
                            )
                            ->pluck(
                                'fingerprint'
                            )
                    );
            }

            $existingLookup =
                array_fill_keys(
                    $existingFingerprints
                        ->unique()
                        ->values()
                        ->all(),
                    true
                );

            $newRows = array_values(
                array_filter(
                    $prepared,
                    static fn (array $row): bool =>
                        ! isset(
                            $existingLookup[
                                $row['fingerprint']
                            ]
                        )
                )
            );

            $duplicateRows =
                count($prepared)
                - count($newRows);

            abort_if(
                $newRows === [],
                422,
                'Every transaction in this statement already exists.'
            );

            $result = DB::transaction(
                function () use (
                    $request,
                    $data,
                    $file,
                    $extension,
                    $storedPath,
                    $checksum,
                    $newRows,
                    $duplicateRows
                ): array {
                    $importId = DB::table(
                        'finance_bank_statement_imports'
                    )->insertGetId([
                        'original_filename' =>
                            $file->getClientOriginalName(),

                        'stored_path' =>
                            $storedPath,

                        'checksum' =>
                            $checksum,

                        'file_type' =>
                            $extension,

                        'bank_name' =>
                            filled(
                                $data['bank_name']
                                ?? null
                            )
                                ? trim(
                                    $data['bank_name']
                                )
                                : null,

                        'account_name' =>
                            filled(
                                $data['account_name']
                                ?? null
                            )
                                ? trim(
                                    $data['account_name']
                                )
                                : null,

                        'account_last4' =>
                            $data['account_last4']
                            ?? null,

                        'row_count' =>
                            count($newRows),

                        'duplicate_rows' =>
                            $duplicateRows,

                        'imported_by' =>
                            $request->user()?->id,

                        'created_at' =>
                            now(),

                        'updated_at' =>
                            now(),
                    ]);

                    $timestamp = now();

                    foreach (
                        array_chunk(
                            $newRows,
                            500
                        )
                        as $chunk
                    ) {
                        DB::table(
                            'finance_bank_transactions'
                        )->insert(
                            array_map(
                                static function (
                                    array $row
                                ) use (
                                    $importId,
                                    $timestamp
                                ): array {
                                    return [
                                        ...$row,

                                        'import_id' =>
                                            $importId,

                                        'created_at' =>
                                            $timestamp,

                                        'updated_at' =>
                                            $timestamp,
                                    ];
                                },
                                $chunk
                            )
                        );
                    }

                    return [
                        'import_id' =>
                            $importId,

                        'imported_rows' =>
                            count($newRows),

                        'duplicate_rows' =>
                            $duplicateRows,
                    ];
                }
            );

            $this->audit->log(
                $request,
                'finance_bank_statement.imported',
                'finance_bank_statement_imports',
                $result['import_id'],
                null,
                [
                    ...$result,

                    'original_filename' =>
                        $file->getClientOriginalName(),

                    'checksum' =>
                        $checksum,
                ]
            );

            return response()->json([
                ...$result,

                'message' =>
                    $result['imported_rows']
                    .' bank transaction(s) imported. '
                    .$result['duplicate_rows']
                    .' duplicate row(s) skipped.',
            ], 201);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete(
                $storedPath
            );

            throw $exception;
        }
    }

    public function match(
        Request $request,
        int $transactionId
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $data = $request->validate([
            'source_type' => [
                'required',
                Rule::in([
                    'booking_payment_row',
                    'finance_booking_transaction',
                    'finance_expense',
                    'finance_supplier_transaction',
                ]),
            ],

            'source_id' => [
                'required',
                'integer',
                'min:1',
            ],
        ]);

        $transaction = DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->first();

        abort_if(
            ! $transaction,
            404,
            'Bank transaction not found.'
        );

        [
            $source,
            $direction,
            $amount,
        ] = $this->matchSource(
            $data['source_type'],
            (int) $data['source_id']
        );

        $sourceAlreadyMatched = DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'status',
                'matched'
            )
            ->where(
                'matched_source_type',
                $data['source_type']
            )
            ->where(
                'matched_source_id',
                (int) $data['source_id']
            )
            ->where(
                'id',
                '!=',
                $transactionId
            )
            ->exists();

        abort_if(
            $sourceAlreadyMatched,
            422,
            'This CRM transaction is already matched to another bank row.'
        );

        $bankAmount =
            $direction === 'credit'
                ? (float) $transaction->money_in
                : (float) $transaction->money_out;

        abort_if(
            abs(
                $bankAmount
                - $amount
            ) > 0.009,
            422,
            'The bank amount does not match the selected CRM transaction.'
        );

        $before = (array) $transaction;

        DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->update([
                'status' =>
                    'matched',

                'matched_source_type' =>
                    $data['source_type'],

                'matched_source_id' =>
                    (int) $data['source_id'],

                'matched_by' =>
                    $request->user()?->id,

                'matched_at' =>
                    now(),

                'ignored_by' =>
                    null,

                'ignored_at' =>
                    null,

                'updated_at' =>
                    now(),
            ]);

        $after = (array) DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->first();

        $this->audit->log(
            $request,
            'finance_bank_transaction.matched',
            'finance_bank_transactions',
            $transactionId,
            $before,
            [
                ...$after,
                'matched_source' => $source,
            ]
        );

        return response()->json([
            'data' => $after,
            'message' =>
                'Bank transaction matched successfully.',
        ]);
    }

    public function unmatch(
        Request $request,
        int $transactionId
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $transaction = DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->first();

        abort_if(
            ! $transaction,
            404,
            'Bank transaction not found.'
        );

        abort_unless(
            $transaction->status === 'matched',
            422,
            'Only a matched transaction can be unmatched.'
        );

        $before = (array) $transaction;

        DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->update([
                'status' =>
                    'unmatched',

                'matched_source_type' =>
                    null,

                'matched_source_id' =>
                    null,

                'matched_by' =>
                    null,

                'matched_at' =>
                    null,

                'updated_at' =>
                    now(),
            ]);

        $after = (array) DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->first();

        $this->audit->log(
            $request,
            'finance_bank_transaction.unmatched',
            'finance_bank_transactions',
            $transactionId,
            $before,
            $after
        );

        return response()->json([
            'data' => $after,
            'message' =>
                'Bank transaction returned to unmatched.',
        ]);
    }

    public function ignore(
        Request $request,
        int $transactionId
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $data = $request->validate([
            'notes' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        $transaction = DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->first();

        abort_if(
            ! $transaction,
            404,
            'Bank transaction not found.'
        );

        $before = (array) $transaction;

        DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->update([
                'status' =>
                    'ignored',

                'matched_source_type' =>
                    null,

                'matched_source_id' =>
                    null,

                'matched_by' =>
                    null,

                'matched_at' =>
                    null,

                'ignored_by' =>
                    $request->user()?->id,

                'ignored_at' =>
                    now(),

                'notes' =>
                    filled(
                        $data['notes']
                        ?? null
                    )
                        ? trim(
                            $data['notes']
                        )
                        : $transaction->notes,

                'updated_at' =>
                    now(),
            ]);

        $after = (array) DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->first();

        $this->audit->log(
            $request,
            'finance_bank_transaction.ignored',
            'finance_bank_transactions',
            $transactionId,
            $before,
            $after
        );

        return response()->json([
            'data' => $after,
            'message' =>
                'Bank transaction ignored.',
        ]);
    }


    // FINANCE_BANK_STATEMENTS_RESTORE_V1
    public function restore(
        Request $request,
        int $transactionId
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $transaction = DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->first();

        abort_if(
            ! $transaction,
            404,
            'Bank transaction not found.'
        );

        abort_unless(
            $transaction->status === 'ignored',
            422,
            'Only an ignored transaction can be restored.'
        );

        $before = (array) $transaction;

        DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->update([
                'status' =>
                    'unmatched',

                'ignored_by' =>
                    null,

                'ignored_at' =>
                    null,

                'updated_at' =>
                    now(),
            ]);

        $after = (array) DB::table(
            'finance_bank_transactions'
        )
            ->where(
                'id',
                $transactionId
            )
            ->first();

        $this->audit->log(
            $request,
            'finance_bank_transaction.restored',
            'finance_bank_transactions',
            $transactionId,
            $before,
            $after
        );

        return response()->json([
            'data' => $after,
            'message' =>
                'Bank transaction restored to unmatched.',
        ]);
    }

    private function readRows(
        string $path,
        string $extension
    ): array {
        if ($extension === 'csv') {
            return $this->readCsv(
                $path
            );
        }

        $reader = match ($extension) {
            'xlsx' => new XlsxReader(),
            'ods' => new OdsReader(),

            default => abort(
                422,
                'Unsupported statement format.'
            ),
        };

        $rows = [];

        try {
            $reader->open(
                $path
            );

            foreach (
                $reader->getSheetIterator()
                as $sheet
            ) {
                foreach (
                    $sheet->getRowIterator()
                    as $row
                ) {
                    $rows[] =
                        $row->toArray();
                }

                break;
            }
        } finally {
            $reader->close();
        }

        return $rows;
    }

    private function readCsv(
        string $path
    ): array {
        $handle = fopen(
            $path,
            'rb'
        );

        abort_unless(
            is_resource($handle),
            422,
            'CSV statement could not be opened.'
        );

        $firstLine =
            fgets($handle)
            ?: '';

        rewind($handle);

        $delimiters = [
            ',' => substr_count(
                $firstLine,
                ','
            ),

            ';' => substr_count(
                $firstLine,
                ';'
            ),

            "\t" => substr_count(
                $firstLine,
                "\t"
            ),

            '|' => substr_count(
                $firstLine,
                '|'
            ),
        ];

        arsort($delimiters);

        $delimiter =
            array_key_first(
                $delimiters
            )
            ?: ',';

        $rows = [];

        while (
            (
                $row = fgetcsv(
                    $handle,
                    0,
                    $delimiter
                )
            ) !== false
        ) {
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    private function detectHeader(
        array $rows
    ): array {
        foreach (
            array_slice(
                $rows,
                0,
                30,
                true
            )
            as $rowIndex => $row
        ) {
            $headers = array_map(
                fn ($value): string =>
                    $this->normalizeHeader(
                        $value
                    ),
                $row
            );

            $map = [
                'date' =>
                    $this->headerIndex(
                        $headers,
                        [
                            'date',
                            'transaction date',
                            'posting date',
                            'value date',
                            'booked date',
                        ]
                    ),

                'description' =>
                    $this->headerIndex(
                        $headers,
                        [
                            'description',
                            'transaction description',
                            'details',
                            'transaction details',
                            'narrative',
                            'memo',
                            'payee',
                            'name',
                        ]
                    ),

                'reference' =>
                    $this->headerIndex(
                        $headers,
                        [
                            'reference',
                            'payment reference',
                            'transaction reference',
                            'transaction id',
                            'ref',
                        ]
                    ),

                'credit' =>
                    $this->headerIndex(
                        $headers,
                        [
                            'money in',
                            'credit',
                            'paid in',
                            'deposit',
                            'credits',
                        ]
                    ),

                'debit' =>
                    $this->headerIndex(
                        $headers,
                        [
                            'money out',
                            'debit',
                            'paid out',
                            'withdrawal',
                            'debits',
                        ]
                    ),

                'amount' =>
                    $this->headerIndex(
                        $headers,
                        [
                            'amount',
                            'transaction amount',
                        ]
                    ),

                'type' =>
                    $this->headerIndex(
                        $headers,
                        [
                            'type',
                            'transaction type',
                            'debit credit',
                            'dr cr',
                        ]
                    ),

                'balance' =>
                    $this->headerIndex(
                        $headers,
                        [
                            'balance',
                            'running balance',
                            'closing balance',
                            'available balance',
                        ]
                    ),
            ];

            if (
                $map['date'] !== null
                && $map['description'] !== null
                && (
                    $map['credit'] !== null
                    || $map['debit'] !== null
                    || $map['amount'] !== null
                )
            ) {
                return [
                    (int) $rowIndex,
                    $map,
                ];
            }
        }

        abort(
            422,
            'Statement headers were not recognised. '
            .'Required columns are Date Description and '
            .'Money In Money Out or Amount.'
        );
    }

    private function parseRow(
        array $row,
        array $map,
        int $rowNumber
    ): ?array {
        $value = static function (
            ?int $index
        ) use ($row) {
            return $index === null
                ? null
                : (
                    $row[$index]
                    ?? null
                );
        };

        $date = $this->parseDate(
            $value(
                $map['date']
            )
        );

        $description = trim(
            (string) (
                $value(
                    $map['description']
                )
                ?? ''
            )
        );

        if (
            $date === null
            || $description === ''
        ) {
            return null;
        }

        $moneyIn =
            $map['credit'] !== null
                ? abs(
                    $this->parseMoney(
                        $value(
                            $map['credit']
                        )
                    )
                )
                : 0.0;

        $moneyOut =
            $map['debit'] !== null
                ? abs(
                    $this->parseMoney(
                        $value(
                            $map['debit']
                        )
                    )
                )
                : 0.0;

        if (
            $moneyIn <= 0
            && $moneyOut <= 0
            && $map['amount'] !== null
        ) {
            $amount = $this->parseMoney(
                $value(
                    $map['amount']
                )
            );

            $type = strtolower(
                trim(
                    (string) (
                        $value(
                            $map['type']
                        )
                        ?? ''
                    )
                )
            );

            $isDebit =
                $amount < 0
                || str_contains(
                    $type,
                    'debit'
                )
                || str_contains(
                    $type,
                    'withdraw'
                )
                || $type === 'dr'
                || $type === 'out';

            if ($isDebit) {
                $moneyOut =
                    abs($amount);
            } else {
                $moneyIn =
                    abs($amount);
            }
        }

        if (
            $moneyIn <= 0
            && $moneyOut <= 0
        ) {
            return null;
        }

        $reference = trim(
            (string) (
                $value(
                    $map['reference']
                )
                ?? ''
            )
        );

        $balance =
            $map['balance'] !== null
                ? $this->parseMoneyNullable(
                    $value(
                        $map['balance']
                    )
                )
                : null;

        $description =
            Str::limit(
                $description,
                500,
                ''
            );

        $reference =
            $reference !== ''
                ? Str::limit(
                    $reference,
                    190,
                    ''
                )
                : null;

        $fingerprint = hash(
            'sha256',
            implode('|', [
                $date,
                strtolower(
                    preg_replace(
                        '/\s+/',
                        ' ',
                        $description
                    )
                ),
                strtolower(
                    $reference
                    ?? ''
                ),
                number_format(
                    $moneyIn,
                    2,
                    '.',
                    ''
                ),
                number_format(
                    $moneyOut,
                    2,
                    '.',
                    ''
                ),
                $balance === null
                    ? ''
                    : number_format(
                        $balance,
                        2,
                        '.',
                        ''
                    ),
            ])
        );

        return [
            'row_number' =>
                $rowNumber,

            'transaction_date' =>
                $date,

            'description' =>
                $description,

            'reference' =>
                $reference,

            'money_in' =>
                round(
                    $moneyIn,
                    2
                ),

            'money_out' =>
                round(
                    $moneyOut,
                    2
                ),

            'balance' =>
                $balance,

            'currency' =>
                'GBP',

            'fingerprint' =>
                $fingerprint,

            'status' =>
                'unmatched',

            'matched_source_type' =>
                null,

            'matched_source_id' =>
                null,

            'matched_by' =>
                null,

            'matched_at' =>
                null,

            'ignored_by' =>
                null,

            'ignored_at' =>
                null,

            'notes' =>
                null,

            'raw_data' =>
                json_encode(
                    array_values($row),
                    JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
                ),
        ];
    }

    private function parseDate(
        mixed $value
    ): ?string {
        if (
            $value instanceof DateTimeInterface
        ) {
            return $value->format(
                'Y-m-d'
            );
        }

        if (
            is_numeric($value)
            && (float) $value > 20000
        ) {
            return Carbon::create(
                1899,
                12,
                30,
                0,
                0,
                0,
                'Europe/London'
            )
                ->addDays(
                    (int) floor(
                        (float) $value
                    )
                )
                ->toDateString();
        }

        $raw = trim(
            (string) $value
        );

        if ($raw === '') {
            return null;
        }

        foreach (
            [
                'd/m/Y',
                'd-m-Y',
                'Y-m-d',
                'd/m/y',
                'd M Y',
                'j M Y',
                'd F Y',
                'j F Y',
                'm/d/Y',
            ]
            as $format
        ) {
            try {
                $date =
                    Carbon::createFromFormat(
                        $format,
                        $raw,
                        'Europe/London'
                    );

                if (
                    $date
                    && $date->format(
                        $format
                    ) === $raw
                ) {
                    return $date
                        ->toDateString();
                }
            } catch (Throwable) {
            }
        }

        try {
            return Carbon::parse(
                $raw,
                'Europe/London'
            )->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function parseMoney(
        mixed $value
    ): float {
        if (
            $value === null
            || $value === ''
        ) {
            return 0.0;
        }

        if (is_numeric($value)) {
            return round(
                (float) $value,
                2
            );
        }

        $raw = trim(
            (string) $value
        );

        if ($raw === '') {
            return 0.0;
        }

        $negative =
            str_contains(
                $raw,
                '('
            )
            && str_contains(
                $raw,
                ')'
            );

        $clean = preg_replace(
            '/[^0-9.\-]/',
            '',
            str_replace(
                ',',
                '',
                $raw
            )
        );

        if (
            $clean === ''
            || $clean === '-'
            || ! is_numeric($clean)
        ) {
            return 0.0;
        }

        $amount = (float) $clean;

        if (
            $negative
            && $amount > 0
        ) {
            $amount *= -1;
        }

        return round(
            $amount,
            2
        );
    }

    private function parseMoneyNullable(
        mixed $value
    ): ?float {
        if (
            $value === null
            || trim(
                (string) $value
            ) === ''
        ) {
            return null;
        }

        return $this->parseMoney(
            $value
        );
    }

    private function normalizeHeader(
        mixed $header
    ): string {
        $header = strtolower(
            trim(
                preg_replace(
                    '/\s+/',
                    ' ',
                    (string) $header
                )
            )
        );

        return trim(
            preg_replace(
                '/[^a-z0-9 ]/',
                ' ',
                $header
            )
        );
    }

    private function headerIndex(
        array $headers,
        array $aliases
    ): ?int {
        foreach (
            $headers
            as $index => $header
        ) {
            foreach (
                $aliases
                as $alias
            ) {
                if (
                    $header === $alias
                    || str_contains(
                        $header,
                        $alias
                    )
                ) {
                    return (int) $index;
                }
            }
        }

        return null;
    }

    private function suggestionsFor(
        object $transaction
    ): array {
        $date = Carbon::parse(
            $transaction->transaction_date,
            'Europe/London'
        );

        $from = $date
            ->copy()
            ->subDays(3)
            ->toDateString();

        $to = $date
            ->copy()
            ->addDays(3)
            ->toDateString();

        $suggestions = collect();

        if (
            (float) $transaction->money_in
            > 0
        ) {
            if (
                DB::getSchemaBuilder()
                    ->hasTable(
                        'booking_payment_rows'
                    )
            ) {
                $suggestions =
                    $suggestions->merge(
                        DB::table(
                            'booking_payment_rows as payment'
                        )
                            ->join(
                                'bookings as booking',
                                'booking.id',
                                '=',
                                'payment.booking_id'
                            )
                            ->whereBetween(
                                'payment.payment_date',
                                [
                                    $from,
                                    $to,
                                ]
                            )
                            ->where(
                                'payment.amount',
                                (float) $transaction->money_in
                            )
                            ->select([
                                DB::raw(
                                    '"booking_payment_row" as source_type'
                                ),

                                'payment.id as source_id',
                                'payment.booking_id',
                                'booking.booking_no',
                                'booking.customer_name',
                                'payment.payment_date as source_date',
                                'payment.amount',
                                'payment.payment_reference as reference',
                            ])
                            ->limit(5)
                            ->get()
                    );
            }

            if (
                DB::getSchemaBuilder()
                    ->hasTable(
                        'finance_booking_transactions'
                    )
            ) {
                $suggestions =
                    $suggestions->merge(
                        DB::table(
                            'finance_booking_transactions as finance'
                        )
                            ->join(
                                'bookings as booking',
                                'booking.id',
                                '=',
                                'finance.booking_id'
                            )
                            ->whereBetween(
                                'finance.transaction_date',
                                [
                                    $from,
                                    $to,
                                ]
                            )
                            ->where(
                                'finance.direction',
                                'credit'
                            )
                            ->where(
                                'finance.amount',
                                (float) $transaction->money_in
                            )
                            ->where(
                                'finance.status',
                                '!=',
                                'voided'
                            )
                            ->select([
                                DB::raw(
                                    '"finance_booking_transaction" as source_type'
                                ),

                                'finance.id as source_id',
                                'finance.booking_id',
                                'booking.booking_no',
                                'booking.customer_name',
                                'finance.transaction_date as source_date',
                                'finance.amount',
                                'finance.reference',
                            ])
                            ->limit(5)
                            ->get()
                    );
            }
        }

        if (
            (float) $transaction->money_out
            > 0
        ) {
            if (
                DB::getSchemaBuilder()
                    ->hasTable(
                        'finance_expenses'
                    )
            ) {
                $suggestions =
                    $suggestions->merge(
                        DB::table(
                            'finance_expenses'
                        )
                            ->whereBetween(
                                'expense_date',
                                [
                                    $from,
                                    $to,
                                ]
                            )
                            ->where(
                                'amount',
                                (float) $transaction->money_out
                            )
                            ->where(
                                'status',
                                '!=',
                                'voided'
                            )
                            ->select([
                                DB::raw(
                                    '"finance_expense" as source_type'
                                ),

                                'id as source_id',
                                'booking_id',
                                DB::raw(
                                    'NULL as booking_no'
                                ),

                                'description as customer_name',
                                'expense_date as source_date',
                                'amount',
                                'reference',
                            ])
                            ->limit(5)
                            ->get()
                    );
            }

            if (
                DB::getSchemaBuilder()
                    ->hasTable(
                        'finance_supplier_transactions'
                    )
            ) {
                $suggestions =
                    $suggestions->merge(
                        DB::table(
                            'finance_supplier_transactions as supplier_transaction'
                        )
                            ->leftJoin(
                                'finance_suppliers as supplier',
                                'supplier.id',
                                '=',
                                'supplier_transaction.supplier_id'
                            )
                            ->whereBetween(
                                'supplier_transaction.transaction_date',
                                [
                                    $from,
                                    $to,
                                ]
                            )
                            ->where(
                                'supplier_transaction.entry_type',
                                'payment'
                            )
                            ->where(
                                'supplier_transaction.amount',
                                (float) $transaction->money_out
                            )
                            ->where(
                                'supplier_transaction.status',
                                '!=',
                                'voided'
                            )
                            ->select([
                                DB::raw(
                                    '"finance_supplier_transaction" as source_type'
                                ),

                                'supplier_transaction.id as source_id',
                                'supplier_transaction.booking_id',
                                DB::raw(
                                    'NULL as booking_no'
                                ),

                                'supplier.name as customer_name',
                                'supplier_transaction.transaction_date as source_date',
                                'supplier_transaction.amount',
                                'supplier_transaction.reference',
                            ])
                            ->limit(5)
                            ->get()
                    );
            }
        }

        return $suggestions
            ->take(8)
            ->map(
                static fn ($row): array =>
                    (array) $row
            )
            ->values()
            ->all();
    }

    private function matchSource(
        string $sourceType,
        int $sourceId
    ): array {
        return match ($sourceType) {
            'booking_payment_row' =>
                $this->bookingPaymentSource(
                    $sourceId
                ),

            'finance_booking_transaction' =>
                $this->financeBookingSource(
                    $sourceId
                ),

            'finance_expense' =>
                $this->expenseSource(
                    $sourceId
                ),

            'finance_supplier_transaction' =>
                $this->supplierSource(
                    $sourceId
                ),

            default => abort(
                422,
                'Unsupported CRM transaction source.'
            ),
        };
    }

    private function bookingPaymentSource(
        int $id
    ): array {
        $row = DB::table(
            'booking_payment_rows'
        )
            ->where(
                'id',
                $id
            )
            ->first();

        abort_if(
            ! $row,
            404,
            'Booking payment row not found.'
        );

        return [
            (array) $row,
            'credit',
            (float) $row->amount,
        ];
    }

    private function financeBookingSource(
        int $id
    ): array {
        $row = DB::table(
            'finance_booking_transactions'
        )
            ->where(
                'id',
                $id
            )
            ->where(
                'status',
                '!=',
                'voided'
            )
            ->first();

        abort_if(
            ! $row,
            404,
            'Finance booking transaction not found.'
        );

        return [
            (array) $row,
            $row->direction,
            (float) $row->amount,
        ];
    }

    private function expenseSource(
        int $id
    ): array {
        $row = DB::table(
            'finance_expenses'
        )
            ->where(
                'id',
                $id
            )
            ->where(
                'status',
                '!=',
                'voided'
            )
            ->first();

        abort_if(
            ! $row,
            404,
            'Finance expense not found.'
        );

        return [
            (array) $row,
            'debit',
            (float) $row->amount,
        ];
    }

    private function supplierSource(
        int $id
    ): array {
        $row = DB::table(
            'finance_supplier_transactions'
        )
            ->where(
                'id',
                $id
            )
            ->where(
                'status',
                '!=',
                'voided'
            )
            ->first();

        abort_if(
            ! $row,
            404,
            'Supplier transaction not found.'
        );

        return [
            (array) $row,

            $row->entry_type === 'refund'
                ? 'credit'
                : 'debit',

            (float) $row->amount,
        ];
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

    private function ensureAvailable(): void
    {
        abort_unless(
            DB::getSchemaBuilder()->hasTable(
                'finance_bank_statement_imports'
            )
            && DB::getSchemaBuilder()->hasTable(
                'finance_bank_transactions'
            ),
            503,
            'Bank statement migration has not been applied.'
        );
    }
}
