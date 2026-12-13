<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class LegacyBookingArchiveController extends Controller
{
    // LEGACY_BOOKINGS_ARCHIVE_UI_V1_1

    // LEGACY_BOOKING_ACCESS_POLICY_V1_20261006
    // LEGACY_BOOKING_ROLE_POLICY_V3_20261007
    private const ROLES = [
        'Super Admin',
        'Admin',
        'Manager',
        'Team Lead',
        'Agent',
    ];

    private const SOURCES = [
        'rrnewpanel' => 'RR New Panel',
        'rrpanel' => 'RR Old Panel',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->authorizeUser($request);
        $this->ensureArchive();

        $validated = $request->validate([
            'source' => [
                'nullable',
                Rule::in(array_keys(self::SOURCES)),
            ],
            'q' => [
                'nullable',
                'string',
                'max:160',
            ],
            'status' => [
                'nullable',
                'string',
                'max:120',
            ],
            'date' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            // LEGACY_BOOKING_DATE_RANGE_V4_20260921
            'date_from' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            'date_to' => [
                'nullable',
                'date_format:Y-m-d',
            ],
            'page' => [
                'nullable',
                'integer',
                'min:1',
            ],
            'per_page' => [
                'nullable',
                'integer',
                'min:10',
                'max:100',
            ],
        ]);

        $source =
            $validated['source']
            ?? 'rrnewpanel';

        // LEGACY_IB_SEARCH_V2

        $search = trim(
            (string) (
                $validated['q']
                ?? ''
            )
        );

        $ibSearch = preg_match(
            '/^IBE?\\s*(\\d+)$/i',
            $search,
            $ibMatch
        )
            ? $ibMatch[1]
            : $search;

        $ibLike = '%'.$ibSearch.'%';

        $status = trim(
            (string) (
                $validated['status']
                ?? ''
            )
        );

        // LEGACY_BOOKING_EXACT_DATE_FILTER_V1_20260919
        $date = trim(
            (string) (
                $validated['date']
                ?? ''
            )
        );

        $dateFrom = trim(
            (string) (
                $validated['date_from']
                ?? ''
            )
        );

        $dateTo = trim(
            (string) (
                $validated['date_to']
                ?? ''
            )
        );

        if (
            $dateFrom !== ''
            && $dateTo !== ''
            && $dateTo < $dateFrom
        ) {
            abort(
                422,
                'To date must be on or after From date.'
            );
        }

        $perPage = min(
            100,
            max(
                10,
                (int) (
                    $validated['per_page']
                    ?? 50
                )
            )
        );

        $query = DB::table(
            'legacy_booking_archives'
        )->where(
            'source_key',
            $source
        );

        if (
            $status !== ''
            && $status !== 'all'
        ) {
            $query->where(
                'booking_status',
                $status
            );
        }

        if ($date !== '') {
            $query->whereRaw(
                "COALESCE(
                    STR_TO_DATE(NULLIF(TRIM(booking_date_raw), ''), '%Y-%m-%d'),
                    STR_TO_DATE(NULLIF(TRIM(booking_date_raw), ''), '%Y-%m-%d %H:%i:%s'),
                    STR_TO_DATE(NULLIF(TRIM(booking_date_raw), ''), '%d-%b-%Y'),
                    STR_TO_DATE(NULLIF(TRIM(booking_date_raw), ''), '%d/%m/%Y'),
                    STR_TO_DATE(NULLIF(TRIM(booking_date_raw), ''), '%d-%m-%Y'),
                    STR_TO_DATE(NULLIF(TRIM(booking_date_raw), ''), '%d %b %Y')
                ) = ?",
                [$date]
            );
        }

        // LEGACY_DATE_RANGE_SQL_V4
        if (
            $dateFrom !== ''
            || $dateTo !== ''
        ) {
            $legacyBookingDateSql = <<<'SQL'
COALESCE(
    STR_TO_DATE(
        LEFT(booking_date_raw, 10),
        '%Y-%m-%d'
    ),
    STR_TO_DATE(
        booking_date_raw,
        '%d/%m/%Y'
    ),
    STR_TO_DATE(
        booking_date_raw,
        '%d-%m-%Y'
    ),
    STR_TO_DATE(
        booking_date_raw,
        '%d-%b-%Y'
    ),
    STR_TO_DATE(
        booking_date_raw,
        '%d %b %Y'
    ),
    STR_TO_DATE(
        booking_date_raw,
        '%d %M %Y'
    )
)
SQL;

            if ($dateFrom !== '') {
                $query->whereRaw(
                    $legacyBookingDateSql.' >= ?',
                    [$dateFrom]
                );
            }

            if ($dateTo !== '') {
                $query->whereRaw(
                    $legacyBookingDateSql.' <= ?',
                    [$dateTo]
                );
            }
        }

        if ($search !== '') {
            $like = '%'.$search.'%';

            $query->where(
                function ($nested) use ($like, $ibLike): void {
                    $nested
                        ->whereRaw(
                            'CAST(legacy_booking_no AS CHAR) LIKE ?',
                            [$like]
                        )
                        ->orWhere(
                            'customer_name',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'customer_email',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'customer_phone',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'agent_name',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'supplier',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'pnr',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'departure_airport',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'destination_airport',
                            'like',
                            $like
                        )
                        ->orWhere(
                            'archive_json',
                            'like',
                            $ibLike
                        );
                }
            );
        }

        $paginator = $query
            ->orderByDesc(
                'legacy_booking_no'
            )
            ->paginate(
                $perPage
            );

        $rows = collect(
            $paginator->items()
        )
            ->map(
                fn (object $row): array =>
                    $this->summary($row)
            )
            ->values();

        $counts = DB::table(
            'legacy_booking_archives'
        )
            ->select(
                'source_key',
                DB::raw(
                    'COUNT(*) AS total'
                )
            )
            ->groupBy(
                'source_key'
            )
            ->pluck(
                'total',
                'source_key'
            )
            ->map(
                fn ($value): int =>
                    (int) $value
            )
            ->all();

        $statuses = DB::table(
            'legacy_booking_archives'
        )
            ->where(
                'source_key',
                $source
            )
            ->whereNotNull(
                'booking_status'
            )
            ->where(
                'booking_status',
                '<>',
                ''
            )
            ->distinct()
            ->orderBy(
                'booking_status'
            )
            ->pluck(
                'booking_status'
            )
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'source' => $source,
                'source_label' =>
                    self::SOURCES[$source],

                'source_counts' =>
                    $counts,

                'statuses' =>
                    $statuses,

                'page' =>
                    $paginator->currentPage(),

                'per_page' =>
                    $paginator->perPage(),

                'total' =>
                    $paginator->total(),

                'last_page' =>
                    $paginator->lastPage(),

                'read_only' => true,
            ],
        ]);
    }

    public function show(
        Request $request,
        string $source,
        int $bookingNo
    ): JsonResponse {
        $this->authorizeUser($request);
        $this->ensureArchive();

        abort_unless(
            isset(self::SOURCES[$source]),
            404,
            'Legacy source not found.'
        );

        $row = DB::table(
            'legacy_booking_archives'
        )
            ->where(
                'source_key',
                $source
            )
            ->where(
                'legacy_booking_no',
                $bookingNo
            )
            ->first();

        abort_unless(
            $row,
            404,
            'Legacy booking not found.'
        );

        $archive = json_decode(
            (string) $row->archive_json,
            true
        );

        if (! is_array($archive)) {
            $archive = [];
        }

        return response()->json([
            'data' => [
                'summary' =>
                    $this->summary($row),

                'booking' =>
                    is_array(
                        $archive['booking']
                        ?? null
                    )
                        ? $archive['booking']
                        : [],

                'related' =>
                    is_array(
                        $archive['related']
                        ?? null
                    )
                        ? $archive['related']
                        : [],

                'read_only' => true,
            ],
        ]);
    }

    private function summary(object $row): array
    {
        return [
            'source_key' =>
                $row->source_key,

            'source_label' =>
                $row->source_label,

            'legacy_booking_no' =>
                (int) $row->legacy_booking_no,

            'booking_date' =>
                $row->booking_date_raw,

            'status' =>
                $row->booking_status,

            'customer_name' =>
                $row->customer_name,

            'customer_email' =>
                $row->customer_email,

            'customer_phone' =>
                $row->customer_phone,

            'agent_name' =>
                $row->agent_name,

            'brand' =>
                $row->brand,

            'supplier' =>
                $row->supplier,

            'pnr' =>
                $row->pnr,

            'departure_airport' =>
                $row->departure_airport,

            'destination_airport' =>
                $row->destination_airport,

            'departure_date' =>
                $row->departure_date_raw,

            'return_date' =>
                $row->return_date_raw,

            'passenger_total' =>
                (float) (
                    $row->derived_passenger_total
                    ?? 0
                ),
        ];
    }

    private function authorizeUser(
        Request $request
    ): void {
        $user = $request->user();

        $role = trim(
            (string) (
                $user?->role
                ?? ''
            )
        );

        $email = strtolower(
            trim(
                (string) (
                    $user?->email
                    ?? ''
                )
            )
        );

        // LEGACY_BOOKING_AWAIS_BACKEND_DENY_V1_20261006
        $awaisExcluded =
            (int) (
                $user?->id
                ?? 0
            ) === 17
            || $email ===
                'mawaisk308@gmail.com';

        abort_if(
            $awaisExcluded,
            403,
            'Legacy booking archive access denied.'
        );

        abort_unless(
            in_array(
                $role,
                self::ROLES,
                true
            ),
            403,
            'Legacy booking archive access denied.'
        );
    }

    private function ensureArchive(): void
    {
        abort_unless(
            Schema::hasTable(
                'legacy_booking_archives'
            ),
            503,
            'Legacy booking archive is not installed.'
        );
    }
}
