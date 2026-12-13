<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class CrmGuardianService
{
    private const PLACEHOLDER_NAMES = [
        '',
        'walk-in customer',
        'walk in customer',
        'legacy customer',
    ];

    public function run(): array
    {
        $this->installReadOnlySqlGuard();

        $checks = [];

        if (! Schema::hasTable('bookings')) {
            return $this->report([
                $this->check(
                    'bookings_table',
                    'CRITICAL',
                    1,
                    'Bookings table is missing.'
                ),
            ]);
        }

        $checks[] =
            $this->placeholderCustomerNames();

        $checks[] =
            $this->duplicateBookingNumbers();

        $checks[] =
            $this->statusPolicy();

        $checks[] =
            $this->paymentIntegrity();

        $checks[] =
            $this->receiptIntegrity();

        $checks[] =
            $this->customerIdentity();

        $checks[] =
            $this->bookingFiles();

        $checks = array_merge(
            $checks,
            $this->sourceGuards()
        );

        return $this->report($checks);
    }

    private function installReadOnlySqlGuard(): void
    {
        $connection =
            DB::connection();

        if (
            ! method_exists(
                $connection,
                'beforeExecuting'
            )
        ) {
            return;
        }

        $connection->beforeExecuting(
            function (
                string $query
            ): void {
                $sql = strtolower(
                    ltrim($query)
                );

                $allowed = [
                    'select ',
                    'select\n',
                    'with ',
                    'pragma ',
                    'show ',
                    'describe ',
                    'desc ',
                    'explain ',
                ];

                foreach (
                    $allowed
                    as $prefix
                ) {
                    if (
                        str_starts_with(
                            $sql,
                            $prefix
                        )
                    ) {
                        return;
                    }
                }

                throw new RuntimeException(
                    'CRM Guardian blocked a non-read-only SQL statement.'
                );
            }
        );
    }

    private function normalBookings()
    {
        return DB::table('bookings')
            ->when(
                Schema::hasColumn(
                    'bookings',
                    'booking_no'
                ),
                fn ($query) =>
                    $query->where(
                        'booking_no',
                        'like',
                        'RR-%'
                    )
            );
    }

    private function placeholderCustomerNames(): array
    {
        if (
            ! Schema::hasColumn(
                'bookings',
                'customer_name'
            )
        ) {
            return $this->skip(
                'customer_name_integrity',
                'customer_name column unavailable.'
            );
        }

        $rows =
            $this->normalBookings()
                ->whereIn(
                    DB::raw(
                        'LOWER(TRIM(COALESCE(customer_name, "")))'
                    ),
                    self::PLACEHOLDER_NAMES
                )
                ->orderBy('id')
                ->limit(25)
                ->get([
                    'id',
                    'booking_no',
                    'customer_name',
                ]);

        return $this->check(
            'customer_name_integrity',
            $rows->isEmpty()
                ? 'PASS'
                : 'CRITICAL',
            $rows->count(),
            $rows->isEmpty()
                ? 'No normal RR booking has a placeholder customer name.'
                : 'Normal RR bookings contain blank/artificial customer names.',
            $rows
                ->map(
                    fn ($row) => [
                        'booking_no' =>
                            $row->booking_no
                            ?? null,

                        'customer_name' =>
                            $row->customer_name
                            ?? null,
                    ]
                )
                ->all()
        );
    }

    private function duplicateBookingNumbers(): array
    {
        if (
            ! Schema::hasColumn(
                'bookings',
                'booking_no'
            )
        ) {
            return $this->skip(
                'duplicate_booking_numbers',
                'booking_no column unavailable.'
            );
        }

        $rows =
            DB::table('bookings')
                ->where(
                    'booking_no',
                    'like',
                    'RR-%'
                )
                ->whereNotNull(
                    'booking_no'
                )
                ->selectRaw(
                    'booking_no, COUNT(*) AS total'
                )
                ->groupBy(
                    'booking_no'
                )
                ->havingRaw(
                    'COUNT(*) > 1'
                )
                ->orderByDesc(
                    'total'
                )
                ->limit(25)
                ->get();

        return $this->check(
            'duplicate_booking_numbers',
            $rows->isEmpty()
                ? 'PASS'
                : 'CRITICAL',
            $rows->count(),
            $rows->isEmpty()
                ? 'RR booking numbers are unique.'
                : 'Duplicate RR booking numbers detected.',
            $rows
                ->map(
                    fn ($row) => [
                        'booking_no' =>
                            $row->booking_no,

                        'records' =>
                            (int)
                            $row->total,
                    ]
                )
                ->all()
        );
    }

    private function statusPolicy(): array
    {
        if (
            ! Schema::hasColumn(
                'bookings',
                'status'
            )
        ) {
            return $this->skip(
                'booking_status_policy',
                'Booking status column unavailable.'
            );
        }

        if (
            ! class_exists(
                BookingStatusPolicy::class
            )
        ) {
            return $this->check(
                'booking_status_policy',
                'CRITICAL',
                1,
                'Shared BookingStatusPolicy class is missing.'
            );
        }

        $statuses =
            $this->normalBookings()
                ->selectRaw(
                    'LOWER(TRIM(COALESCE(status, ""))) AS status_name, COUNT(*) AS total'
                )
                ->groupByRaw(
                    'LOWER(TRIM(COALESCE(status, "")))'
                )
                ->get();

        $allowedSpecial = [
            'draft',
            'deleted',
            'archived',
        ];

        $unknown = [];

        foreach (
            $statuses
            as $status
        ) {
            $name =
                trim(
                    (string)
                    $status->status_name
                );

            if (
                in_array(
                    $name,
                    $allowedSpecial,
                    true
                )
            ) {
                continue;
            }

            if (
                BookingStatusPolicy::bucketForStatus(
                    $name
                ) === null
            ) {
                $unknown[] = [
                    'status' => $name,
                    'records' =>
                        (int)
                        $status->total,
                ];
            }
        }

        return $this->check(
            'booking_status_policy',
            $unknown === []
                ? 'PASS'
                : 'WARNING',
            count($unknown),
            $unknown === []
                ? 'All operational booking statuses map to the shared policy.'
                : 'Unmapped booking statuses need review.',
            $unknown
        );
    }

    private function paymentIntegrity(): array
    {
        if (
            ! Schema::hasTable(
                'booking_payment_rows'
            )
            || ! Schema::hasColumn(
                'booking_payment_rows',
                'booking_id'
            )
            || ! Schema::hasColumn(
                'booking_payment_rows',
                'amount'
            )
            || ! Schema::hasColumn(
                'bookings',
                'paid_amount'
            )
        ) {
            return $this->skip(
                'payment_total_integrity',
                'Payment-row comparison is not available on this schema.'
            );
        }

        $sums =
            DB::table(
                'booking_payment_rows'
            )
                ->selectRaw(
                    'booking_id, SUM(COALESCE(amount, 0)) AS payment_total, COUNT(*) AS rows_count'
                )
                ->groupBy(
                    'booking_id'
                )
                ->get()
                ->keyBy(
                    fn ($row) =>
                        (int)
                        $row->booking_id
                );

        if ($sums->isEmpty()) {
            return $this->check(
                'payment_total_integrity',
                'PASS',
                0,
                'No payment rows require reconciliation.'
            );
        }

        $bookingIds =
            $sums
                ->keys()
                ->values()
                ->all();

        $bookings =
            DB::table('bookings')
                ->whereIn(
                    'id',
                    $bookingIds
                )
                ->when(
                    Schema::hasColumn(
                        'bookings',
                        'booking_no'
                    ),
                    fn ($query) =>
                        $query->where(
                            'booking_no',
                            'like',
                            'RR-%'
                        )
                )
                ->get([
                    'id',
                    'booking_no',
                    'paid_amount',
                ]);

        $issues = [];

        foreach (
            $bookings
            as $booking
        ) {
            $sum =
                $sums->get(
                    (int)
                    $booking->id
                );

            if (! $sum) {
                continue;
            }

            $paymentTotal =
                round(
                    (float)
                    $sum->payment_total,
                    2
                );

            $storedPaid =
                round(
                    (float) (
                        $booking->paid_amount
                        ?? 0
                    ),
                    2
                );

            if (
                abs(
                    $paymentTotal
                    - $storedPaid
                ) <= 0.01
            ) {
                continue;
            }

            $issues[] = [
                'booking_no' =>
                    $booking->booking_no
                    ?? null,

                'booking_paid_amount' =>
                    $storedPaid,

                'payment_rows_total' =>
                    $paymentTotal,

                'difference' =>
                    round(
                        $storedPaid
                        - $paymentTotal,
                        2
                    ),

                'payment_rows' =>
                    (int)
                    $sum->rows_count,
            ];
        }

        return $this->check(
            'payment_total_integrity',
            $issues === []
                ? 'PASS'
                : 'WARNING',
            count($issues),
            $issues === []
                ? 'Booking paid totals agree with payment rows.'
                : 'Some bookings have stored paid totals different from payment rows.',
            array_slice(
                $issues,
                0,
                25
            )
        );
    }

    private function receiptIntegrity(): array
    {
        if (
            ! Schema::hasTable(
                'booking_receipts'
            )
            || ! Schema::hasColumn(
                'booking_receipts',
                'booking_id'
            )
        ) {
            return $this->skip(
                'receipt_integrity',
                'Booking receipt table unavailable.'
            );
        }

        $required = [
            'paid_amount',
            'balance_amount',
            'total_amount',
        ];

        foreach (
            $required
            as $column
        ) {
            if (
                ! Schema::hasColumn(
                    'booking_receipts',
                    $column
                )
            ) {
                return $this->skip(
                    'receipt_integrity',
                    "Receipt {$column} column unavailable."
                );
            }
        }

        $rows =
            DB::table(
                'booking_receipts as receipt'
            )
                ->join(
                    'bookings',
                    'bookings.id',
                    '=',
                    'receipt.booking_id'
                )
                ->when(
                    Schema::hasColumn(
                        'bookings',
                        'booking_no'
                    ),
                    fn ($query) =>
                        $query
                            ->where(
                                'bookings.booking_no',
                                'like',
                                'RR-%'
                            )
                )
                ->whereRaw(
                    'ABS((COALESCE(receipt.total_amount, 0) - COALESCE(receipt.paid_amount, 0)) - COALESCE(receipt.balance_amount, 0)) > 0.01'
                )
                ->orderByDesc(
                    'receipt.id'
                )
                ->limit(25)
                ->get([
                    'bookings.booking_no',
                    'receipt.id as receipt_id',
                    'receipt.total_amount',
                    'receipt.paid_amount',
                    'receipt.balance_amount',
                ]);

        return $this->check(
            'receipt_integrity',
            $rows->isEmpty()
                ? 'PASS'
                : 'WARNING',
            $rows->count(),
            $rows->isEmpty()
                ? 'Stored receipt balances are mathematically consistent.'
                : 'Receipt balance mismatches detected.',
            $rows
                ->map(
                    fn ($row) => [
                        'booking_no' =>
                            $row->booking_no,

                        'receipt_id' =>
                            (int)
                            $row->receipt_id,

                        'total' =>
                            (float)
                            $row->total_amount,

                        'paid' =>
                            (float)
                            $row->paid_amount,

                        'stored_balance' =>
                            (float)
                            $row->balance_amount,

                        'expected_balance' =>
                            round(
                                (float)
                                $row->total_amount
                                - (float)
                                $row->paid_amount,
                                2
                            ),
                    ]
                )
                ->all()
        );
    }

    private function customerIdentity(): array
    {
        if (
            ! Schema::hasTable(
                'crm_customers'
            )
            || ! Schema::hasColumn(
                'bookings',
                'customer_id'
            )
        ) {
            return $this->skip(
                'customer_identity_links',
                'Customer identity relationship unavailable.'
            );
        }

        $bookingColumns =
            Schema::getColumnListing(
                'bookings'
            );

        $customerColumns =
            Schema::getColumnListing(
                'crm_customers'
            );

        $bookingEmail =
            $this->firstColumn(
                $bookingColumns,
                [
                    'customer_email',
                    'email',
                ]
            );

        $bookingPhone =
            $this->firstColumn(
                $bookingColumns,
                [
                    'customer_phone',
                    'phone_no',
                    'phone',
                ]
            );

        $customerEmail =
            $this->firstColumn(
                $customerColumns,
                [
                    'email',
                    'customer_email',
                ]
            );

        $customerPhone =
            $this->firstColumn(
                $customerColumns,
                [
                    'phone',
                    'customer_phone',
                    'phone_no',
                ]
            );

        if (
            ! $bookingEmail
            && ! $bookingPhone
        ) {
            return $this->skip(
                'customer_identity_links',
                'Booking contact columns unavailable.'
            );
        }

        $select = [
            'id',
            'booking_no',
            'customer_id',
        ];

        if ($bookingEmail) {
            $select[] =
                $bookingEmail;
        }

        if ($bookingPhone) {
            $select[] =
                $bookingPhone;
        }

        $bookings =
            $this->normalBookings()
                ->whereNotNull(
                    'customer_id'
                )
                ->get($select);

        $customerIds =
            $bookings
                ->pluck(
                    'customer_id'
                )
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        if (
            $customerIds->isEmpty()
        ) {
            return $this->check(
                'customer_identity_links',
                'PASS',
                0,
                'No linked customer records require comparison.'
            );
        }

        $customerSelect = [
            'id',
        ];

        if ($customerEmail) {
            $customerSelect[] =
                $customerEmail;
        }

        if ($customerPhone) {
            $customerSelect[] =
                $customerPhone;
        }

        $customers =
            DB::table(
                'crm_customers'
            )
                ->whereIn(
                    'id',
                    $customerIds
                )
                ->get(
                    $customerSelect
                )
                ->keyBy(
                    fn ($row) =>
                        (int) $row->id
                );

        $issues = [];

        foreach (
            $bookings
            as $booking
        ) {
            $customer =
                $customers->get(
                    (int)
                    $booking->customer_id
                );

            if (! $customer) {
                $issues[] = [
                    'booking_no' =>
                        $booking->booking_no
                        ?? null,

                    'customer_id' =>
                        (int)
                        $booking->customer_id,

                    'problem' =>
                        'Linked customer record missing.',
                ];

                continue;
            }

            $emailMismatch = false;
            $phoneMismatch = false;

            if (
                $bookingEmail
                && $customerEmail
            ) {
                $a =
                    $this->email(
                        $booking->{$bookingEmail}
                        ?? null
                    );

                $b =
                    $this->email(
                        $customer->{$customerEmail}
                        ?? null
                    );

                $emailMismatch =
                    $a !== ''
                    && $b !== ''
                    && $a !== $b;
            }

            if (
                $bookingPhone
                && $customerPhone
            ) {
                $a =
                    $this->phone(
                        $booking->{$bookingPhone}
                        ?? null
                    );

                $b =
                    $this->phone(
                        $customer->{$customerPhone}
                        ?? null
                    );

                $phoneMismatch =
                    $a !== ''
                    && $b !== ''
                    && $a !== $b;
            }

            if (
                ! $emailMismatch
                && ! $phoneMismatch
            ) {
                continue;
            }

            $issues[] = [
                'booking_no' =>
                    $booking->booking_no
                    ?? null,

                'customer_id' =>
                    (int)
                    $booking->customer_id,

                'email_mismatch' =>
                    $emailMismatch,

                'phone_mismatch' =>
                    $phoneMismatch,

                'severity_hint' =>
                    (
                        $emailMismatch
                        && $phoneMismatch
                    )
                        ? 'high'
                        : 'review',
            ];
        }

        return $this->check(
            'customer_identity_links',
            $issues === []
                ? 'PASS'
                : 'WARNING',
            count($issues),
            $issues === []
                ? 'Booking-to-customer contact links look consistent.'
                : 'Some booking customer links have contact mismatches.',
            array_slice(
                $issues,
                0,
                25
            )
        );
    }

    private function bookingFiles(): array
    {
        if (
            ! Schema::hasTable(
                'booking_files'
            )
        ) {
            return $this->skip(
                'booking_file_integrity',
                'Booking files table unavailable.'
            );
        }

        $issues = [];

        if (
            Schema::hasColumn(
                'booking_files',
                'booking_id'
            )
        ) {
            $orphans =
                DB::table(
                    'booking_files as file'
                )
                    ->leftJoin(
                        'bookings',
                        'bookings.id',
                        '=',
                        'file.booking_id'
                    )
                    ->whereNull(
                        'bookings.id'
                    )
                    ->limit(25)
                    ->get([
                        'file.id',
                        'file.booking_id',
                        'file.original_name',
                    ]);

            foreach (
                $orphans
                as $row
            ) {
                $issues[] = [
                    'file_id' =>
                        (int) $row->id,

                    'booking_id' =>
                        (int) $row->booking_id,

                    'file' =>
                        $row->original_name
                        ?? null,

                    'problem' =>
                        'Orphan booking file record.',
                ];
            }
        }

        if (
            Schema::hasColumn(
                'booking_files',
                'file_path'
            )
        ) {
            $files =
                DB::table(
                    'booking_files'
                )
                    ->whereNotNull(
                        'file_path'
                    )
                    ->where(
                        'file_path',
                        '<>',
                        ''
                    )
                    ->get([
                        'id',
                        'booking_id',
                        'original_name',
                        'file_path',
                    ]);

            foreach (
                $files
                as $file
            ) {
                if (
                    Storage::disk('local')
                        ->exists(
                            (string)
                            $file->file_path
                        )
                ) {
                    continue;
                }

                $issues[] = [
                    'file_id' =>
                        (int)
                        $file->id,

                    'booking_id' =>
                        (int)
                        $file->booking_id,

                    'file' =>
                        $file->original_name
                        ?? null,

                    'problem' =>
                        'Physical stored file is missing.',
                ];

                if (
                    count($issues)
                    >= 25
                ) {
                    break;
                }
            }
        }

        return $this->check(
            'booking_file_integrity',
            $issues === []
                ? 'PASS'
                : 'WARNING',
            count($issues),
            $issues === []
                ? 'Booking file records and stored files look consistent.'
                : 'Booking file integrity issues detected.',
            $issues
        );
    }

    private function sourceGuards(): array
    {
        $guards = [
            [
                'key' =>
                    'legacy_customer_name_guard',

                'file' =>
                    app_path(
                        'Http/Controllers/LegacyBookingController.php'
                    ),

                'markers' => [
                    'LEGACY_DUPLICATE_CUSTOMER_NAME_RECOVERY_V1_20261007',
                    'LEGACY_DUPLICATE_CUSTOMER_NAME_RESOLVER_V1_20261007',
                ],
            ],

            [
                'key' =>
                    'finance_legacy_isolation_guard',

                'file' =>
                    app_path(
                        'Http/Controllers/FinanceController.php'
                    ),

                'markers' => [
                    'FINANCE_CLIENT_BOOKINGS_LEGACY_ISOLATION_V2_20261007',
                ],
            ],

            [
                'key' =>
                    'finance_status_guard',

                'file' =>
                    app_path(
                        'Http/Controllers/FinanceController.php'
                    ),

                'markers' => [
                    'BOOKING_STATUS_SHARED_POLICY_V1_20261007',
                ],
            ],

            [
                'key' =>
                    'agent_status_guard',

                'file' =>
                    app_path(
                        'Http/Controllers/CrmController.php'
                    ),

                'markers' => [
                    'BOOKING_STATUS_SHARED_POLICY_V1_20261007',
                ],
            ],

            [
                'key' =>
                    'finance_ledger_legacy_guard',

                'file' =>
                    app_path(
                        'Services/FinanceLedgerService.php'
                    ),

                'markers' => [
                    'FINANCE_LEDGER_LEGACY_BOOKING_ISOLATION_V1_20261007',
                ],
            ],
        ];

        $results = [];

        foreach (
            $guards
            as $guard
        ) {
            if (
                ! is_file(
                    $guard['file']
                )
            ) {
                $results[] =
                    $this->check(
                        $guard['key'],
                        'CRITICAL',
                        1,
                        'Protected source file is missing.'
                    );

                continue;
            }

            $source =
                file_get_contents(
                    $guard['file']
                );

            $missing = [];

            foreach (
                $guard['markers']
                as $marker
            ) {
                if (
                    ! str_contains(
                        $source,
                        $marker
                    )
                ) {
                    $missing[] =
                        $marker;
                }
            }

            $results[] =
                $this->check(
                    $guard['key'],
                    $missing === []
                        ? 'PASS'
                        : 'CRITICAL',
                    count($missing),
                    $missing === []
                        ? 'Regression guard is present.'
                        : 'A previously fixed protection marker is missing.',
                    array_map(
                        fn ($marker) => [
                            'missing_marker' =>
                                $marker,
                        ],
                        $missing
                    )
                );
        }

        return $results;
    }

    private function report(
        array $checks
    ): array {
        $critical =
            count(
                array_filter(
                    $checks,
                    fn ($check) =>
                        $check['status']
                        === 'CRITICAL'
                )
            );

        $warnings =
            count(
                array_filter(
                    $checks,
                    fn ($check) =>
                        $check['status']
                        === 'WARNING'
                )
            );

        $passed =
            count(
                array_filter(
                    $checks,
                    fn ($check) =>
                        $check['status']
                        === 'PASS'
                )
            );

        $skipped =
            count(
                array_filter(
                    $checks,
                    fn ($check) =>
                        $check['status']
                        === 'SKIP'
                )
            );

        return [
            'read_only' => true,

            'generated_at' =>
                now()->toIso8601String(),

            'health' =>
                $critical > 0
                    ? 'CRITICAL'
                    : (
                        $warnings > 0
                            ? 'WARNING'
                            : 'PASS'
                    ),

            'summary' => [
                'critical' =>
                    $critical,

                'warnings' =>
                    $warnings,

                'passed' =>
                    $passed,

                'skipped' =>
                    $skipped,

                'checks' =>
                    count($checks),
            ],

            'checks' =>
                $checks,
        ];
    }

    private function check(
        string $key,
        string $status,
        int $findings,
        string $message,
        array $samples = []
    ): array {
        return [
            'key' =>
                $key,

            'status' =>
                $status,

            'findings' =>
                $findings,

            'message' =>
                $message,

            'samples' =>
                $samples,
        ];
    }

    private function skip(
        string $key,
        string $message
    ): array {
        return $this->check(
            $key,
            'SKIP',
            0,
            $message
        );
    }

    private function firstColumn(
        array $available,
        array $candidates
    ): ?string {
        foreach (
            $candidates
            as $candidate
        ) {
            if (
                in_array(
                    $candidate,
                    $available,
                    true
                )
            ) {
                return $candidate;
            }
        }

        return null;
    }

    private function email(
        mixed $value
    ): string {
        return strtolower(
            trim(
                (string) $value
            )
        );
    }

    private function phone(
        mixed $value
    ): string {
        $digits =
            preg_replace(
                '/\D+/',
                '',
                (string) $value
            ) ?? '';

        if (
            str_starts_with(
                $digits,
                '44'
            )
            && strlen(
                $digits
            ) >= 11
        ) {
            $digits =
                '0'.substr(
                    $digits,
                    2
                );
        }

        return $digits;
    }
}
