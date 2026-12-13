<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanceBankBookController extends Controller
{
    // FINANCE_BANK_BOOK_V1B

    public function index(
        Request $request
    ): JsonResponse {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $data = validator(
            $request->query(),
            [
                'from' => [
                    'nullable',
                    'date_format:Y-m-d',
                ],

                'to' => [
                    'nullable',
                    'date_format:Y-m-d',
                ],

                'head_id' => [
                    'nullable',
                    'integer',
                ],

                'search' => [
                    'nullable',
                    'string',
                    'max:120',
                ],
            ]
        )->validate();

        $from = $data['from']
            ?? now()
                ->startOfMonth()
                ->toDateString();

        $to = $data['to']
            ?? now()
                ->endOfMonth()
                ->toDateString();

        abort_if(
            $from > $to,
            422,
            'From date cannot be after To date.'
        );

        $heads = DB::table(
            'finance_transaction_heads'
        )
            ->where(
                'is_active',
                true
            )
            ->get([
                'id',
                'code',
                'name',
                'account_type',
                'normal_balance',
                'system_key',
            ])
            ->sortBy(
                static function ($head): string {
                    $text = strtolower(
                        implode(
                            ' ',
                            [
                                $head->name ?? '',
                                $head->code ?? '',
                                $head->system_key ?? '',
                            ]
                        )
                    );

                    $priority = preg_match(
                        '/bank|cash|card|paypal|revolut|lloyd|anna/',
                        $text
                    )
                        ? '0'
                        : '1';

                    return $priority
                        .'|'
                        .strtolower(
                            (string) $head->name
                        );
                }
            )
            ->values();

        $search = trim((string) ($data['search'] ?? ''));

        $headId = (int) (
            $data['head_id']
            ?? 0
        );

        $selectedHead =
            $headId > 0
                ? $heads->first(
                    static fn ($head): bool =>
                        (int) $head->id
                        === $headId
                )
                : $heads->first();

        abort_if(
            ! $selectedHead,
            422,
            'Select a valid active Transaction Head.'
        );

        $headId =
            (int) $selectedHead->id;

        $normalBalance = strtolower(
            (string) (
                $selectedHead->normal_balance
                ?? 'debit'
            )
        );

        $openingBalance = DB::table(
            'finance_journal_lines as line'
        )
            ->join(
                'finance_journal_entries as entry',
                'entry.id',
                '=',
                'line.journal_entry_id'
            )
            ->where(
                'line.transaction_head_id',
                $headId
            )
            ->whereIn(
                'entry.status',
                [
                    'pending',
                    'approved',
                ]
            )
            ->where(
                'entry.transaction_date',
                '<',
                $from
            )
            ->get([
                'line.side',
                'line.amount',
            ])
            ->sum(
                fn ($line): float =>
                    $this->balanceMovement(
                        (string) $line->side,
                        (float) $line->amount,
                        $normalBalance
                    )
            );

        $rowsQuery = DB::table(
            'finance_journal_lines as line'
        )
            ->join(
                'finance_journal_entries as entry',
                'entry.id',
                '=',
                'line.journal_entry_id'
            )
            ->leftJoin(
                'users as creator',
                'creator.id',
                '=',
                'entry.created_by'
            )
            ->whereIn(
                'entry.status',
                [
                    'pending',
                    'approved',
                ]
            );

        $rowsQuery
            ->where(
                'line.transaction_head_id',
                $headId
            )
            ->whereBetween(
                'entry.transaction_date',
                [
                    $from,
                    $to,
                ]
            );

        if ($search !== '') {
            $normalizedSearch = trim($search);

            $bookingNumber = null;

            if (
                preg_match(
                    '/^(?:RR[-\\s]*)?(\\d+)$/i',
                    $normalizedSearch,
                    $bookingMatch
                )
            ) {
                $bookingNumber =
                    'RR-'.ltrim(
                        $bookingMatch[1],
                        '0'
                    );

                if ($bookingNumber === 'RR-') {
                    $bookingNumber = 'RR-0';
                }
            }

            $journalNumber = null;

            if (
                preg_match(
                    '/^(?:JRN[-\\s]*)?(\\d+)$/i',
                    $normalizedSearch,
                    $journalMatch
                )
            ) {
                $journalNumber =
                    'JRN-'.str_pad(
                        ltrim($journalMatch[1], '0') ?: '0',
                        7,
                        '0',
                        STR_PAD_LEFT
                    );
            }

            $rowsQuery->where(
                function ($query) use (
                    $normalizedSearch,
                    $bookingNumber,
                    $journalNumber
                ): void {
                    if (
                        $bookingNumber !== null
                        && preg_match(
                            '/^(?:RR[-\\s]*)?\\d+$/i',
                            $normalizedSearch
                        )
                    ) {
                        $query->where(
                            'line.booking_reference',
                            '=',
                            $bookingNumber
                        );

                        return;
                    }

                    if ($journalNumber !== null) {
                        $query->where(
                            'entry.entry_no',
                            '=',
                            $journalNumber
                        );

                        return;
                    }

                    $like =
                        '%'.$normalizedSearch.'%';

                    $query
                        ->where(
                            'line.booking_reference',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'entry.entry_no',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'entry.reference',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'entry.description',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'line.memo',
                            'like',
                            $like
                        );
                }
            );
        }

        $rows = $rowsQuery
            ->select([
                'entry.id as entry_id',
                'entry.entry_no',
                'entry.transaction_date',
                'entry.reference',
                'entry.authorization',
                'entry.description',
                'entry.status',
                'entry.created_at',

                'creator.name as created_by_name',

                'line.id as line_id',
                'line.line_no',
                'line.side',
                'line.booking_reference',
                'line.amount',
                'line.memo',
            ])
            ->orderBy(
                'entry.transaction_date'
            )
            ->orderBy(
                'entry.id'
            )
            ->orderBy(
                'line.line_no'
            )
            ->get();

        $runningBalance =
            (float) $openingBalance;

        $moneyInTotal = 0.0;
        $moneyOutTotal = 0.0;

        $records = $rows
            ->map(
                function ($row) use (
                    &$runningBalance,
                    &$moneyInTotal,
                    &$moneyOutTotal,
                    $normalBalance
                ): array {
                    $amount = round(
                        (float) $row->amount,
                        2
                    );

                    $movement =
                        $this->balanceMovement(
                            (string) $row->side,
                            $amount,
                            $normalBalance
                        );

                    $moneyIn =
                        max(
                            $movement,
                            0
                        );

                    $moneyOut =
                        max(
                            -$movement,
                            0
                        );

                    $moneyInTotal +=
                        $moneyIn;

                    $moneyOutTotal +=
                        $moneyOut;

                    $runningBalance +=
                        $movement;

                    return [
                        'entry_id' =>
                            (int) $row->entry_id,

                        'line_id' =>
                            (int) $row->line_id,

                        'entry_no' =>
                            $row->entry_no,

                        'transaction_date' =>
                            $row->transaction_date,

                        'created_at' =>
                            $row->created_at,

                        'created_by_name' =>
                            $row->created_by_name,

                        'description' =>
                            $row->description,

                        'memo' =>
                            $row->memo,

                        'reference' =>
                            $row->reference,

                        'authorization' =>
                            $row->authorization,

                        'booking_reference' =>
                            $row->booking_reference,

                        'status' =>
                            $row->status,

                        'side' =>
                            $row->side,

                        'amount' =>
                            $amount,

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

                        'running_balance' =>
                            round(
                                $runningBalance,
                                2
                            ),
                    ];
                }
            )
            ->values();

        return response()->json([
            'data' =>
                $records,

            'heads' =>
                $heads
                    ->map(
                        static fn ($head): array => [
                            'id' =>
                                (int) $head->id,

                            'code' =>
                                $head->code,

                            'name' =>
                                $head->name,

                            'account_type' =>
                                $head->account_type,

                            'normal_balance' =>
                                $head->normal_balance,
                        ]
                    )
                    ->values(),

            'selected_head' => [
                'id' =>
                    $headId,

                'code' =>
                    $selectedHead->code,

                'name' =>
                    $selectedHead->name,

                'normal_balance' =>
                    $selectedHead->normal_balance,
            ],

            'filters' => [
                'from' =>
                    $from,

                'to' =>
                    $to,

                'head_id' =>
                    $headId,
            ],

            'summary' => [
                'opening_balance' =>
                    round(
                        (float) $openingBalance,
                        2
                    ),

                'money_in' =>
                    round(
                        $moneyInTotal,
                        2
                    ),

                'money_out' =>
                    round(
                        $moneyOutTotal,
                        2
                    ),

                'closing_balance' =>
                    round(
                        $runningBalance,
                        2
                    ),

                'transaction_count' =>
                    $records->count(),
            ],
        ]);
    }

    private function balanceMovement(
        string $side,
        float $amount,
        string $normalBalance
    ): float {
        if ($normalBalance === 'credit') {
            return $side === 'credit'
                ? $amount
                : -$amount;
        }

        return $side === 'debit'
            ? $amount
            : -$amount;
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
            Schema::hasTable(
                'finance_transaction_heads'
            )
            && Schema::hasTable(
                'finance_journal_entries'
            )
            && Schema::hasTable(
                'finance_journal_lines'
            ),
            503,
            'Finance Journal tables are not available.'
        );
    }
}
