<?php

namespace App\Http\Controllers;

use App\Services\PersonalDataCipher;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LegacyDuplicateReceiptController extends Controller
{
    // LEGACY_DUPLICATE_RECEIPTS_DISPLAY_V1_20260918
    public function index(
        Request $request,
        int $bookingId
    ): JsonResponse {
        $booking = DB::table('bookings')
            ->where('id', $bookingId)
            ->first();

        abort_if(
            ! $booking,
            404,
            'Booking not found.'
        );

        $this->authorizeBooking(
            $request,
            $booking
        );

        if (
            ! Schema::hasTable(
                'legacy_panel_import_map'
            )
            || ! Schema::hasTable(
                'booking_payment_rows'
            )
        ) {
            return response()->json(
                $this->emptyPayload()
            );
        }

        $map = DB::table(
            'legacy_panel_import_map'
        )
            ->where(
                'entity',
                'booking_duplicate'
            )
            ->where(
                'local_id',
                $bookingId
            )
            ->orderByDesc('id')
            ->first();

        if (! $map) {
            return response()->json(
                $this->emptyPayload()
            );
        }

        $legacyNo = preg_replace(
            '/[^0-9]/',
            '',
            (string) $map->legacy_id
        ) ?: '';

        if ($legacyNo === '') {
            return response()->json(
                $this->emptyPayload()
            );
        }

        $source = DB::table('bookings')
            ->where(
                'booking_no',
                'LEGACY-'.$legacyNo
            )
            ->first();

        if (! $source) {
            return response()->json(
                $this->emptyPayload(
                    $legacyNo
                )
            );
        }

        $cipher = app(
            PersonalDataCipher::class
        );

        $sourceData = (array)
            $cipher->decryptRecursive(
                (array) $source
            );

        $rows = DB::table(
            'booking_payment_rows'
        )
            ->where(
                'booking_id',
                (int) $source->id
            )
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get()
            ->map(
                static function (
                    object $row
                ): array {
                    $reference =
                        trim(
                            (string) (
                                $row->payment_reference
                                ?? ''
                            )
                        );

                    if ($reference === '') {
                        $reference =
                            trim(
                                (string) (
                                    $row->reference_note
                                    ?? ''
                                )
                            );
                    }

                    return [
                        'id' =>
                            (int) $row->id,

                        'payment_date' =>
                            $row->payment_date,

                        'method' =>
                            $row->method
                            ?: '-',

                        'reference' =>
                            $reference
                            !== ''
                                ? $reference
                                : '-',

                        'amount' =>
                            round(
                                (float)
                                ($row->amount ?? 0),
                                2
                            ),
                    ];
                }
            )
            ->values();

        $received = round(
            (float) $rows->sum('amount'),
            2
        );

        $saleCandidates = [
            $sourceData['total_amount']
                ?? null,

            $sourceData['sale_price']
                ?? null,

            $sourceData['total_sale_price']
                ?? null,

            $sourceData['grand_total']
                ?? null,
        ];

        $saleTotal = collect(
            $saleCandidates
        )
            ->filter(
                static fn ($value): bool =>
                    is_numeric($value)
                    && (float) $value >= 0
            )
            ->map(
                static fn ($value): float =>
                    (float) $value
            )
            ->max();

        $saleTotal =
            $saleTotal !== null
                ? round(
                    (float) $saleTotal,
                    2
                )
                : $received;

        return response()->json([
            'is_legacy_duplicate' => true,

            'legacy_no' =>
                $legacyNo,

            'source_booking_no' =>
                'LEGACY-'.$legacyNo,

            'receipts' =>
                $rows,

            'summary' => [
                'sale_total' =>
                    $saleTotal,

                'total_received' =>
                    $received,

                'amount_pending' =>
                    round(
                        max(
                            0,
                            $saleTotal
                            - $received
                        ),
                        2
                    ),
            ],
        ]);
    }

    private function emptyPayload(
        ?string $legacyNo = null
    ): array {
        return [
            'is_legacy_duplicate' =>
                $legacyNo !== null,

            'legacy_no' =>
                $legacyNo,

            'source_booking_no' =>
                $legacyNo
                    ? 'LEGACY-'.$legacyNo
                    : null,

            'receipts' => [],

            'summary' => [
                'sale_total' => 0,
                'total_received' => 0,
                'amount_pending' => 0,
            ],
        ];
    }

    private function authorizeBooking(
        Request $request,
        object $booking
    ): void {
        $role =
            RbacService::normalizeRole(
                $request->user()?->role
            );

        $allowed =
            RbacService::can(
                $role,
                'bookings',
                'read'
            )
            || RbacService::can(
                $role,
                'customer.receipt.manage',
                'read'
            );

        abort_unless(
            $allowed,
            403,
            'You do not have permission to access this booking.'
        );

        if ($role !== 'Agent') {
            return;
        }

        abort_unless(
            $this->bookingBelongsToUser(
                $booking,
                $request
            ),
            403,
            'This booking belongs to another agent.'
        );
    }

    private function bookingBelongsToUser(
        object $booking,
        Request $request
    ): bool {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        // Preserve existing John RR-1030 exception.
        if (
            (int) $user->id === 3
            && (int) ($booking->id ?? 0)
                === 33
            && (string) (
                $booking->booking_no
                ?? ''
            ) === 'RR-1030'
        ) {
            return true;
        }

        if (
            filled(
                $booking->agent_name
                ?? null
            )
            && (string)
                $booking->agent_name
                === (string)
                $user->name
        ) {
            return true;
        }

        foreach (
            [
                'agent_id',
                'created_by',
                'created_by_id',
                'user_id',
                'assigned_to',
            ]
            as $column
        ) {
            if (
                isset(
                    $booking->{$column}
                )
                && (int)
                    $booking->{$column}
                    === (int)
                    $user->id
            ) {
                return true;
            }
        }

        if (
            ! empty(
                $booking->lead_id
            )
        ) {
            return DB::table(
                'crm_leads'
            )
                ->where(
                    'id',
                    $booking->lead_id
                )
                ->where(
                    'assigned_agent_id',
                    $user->id
                )
                ->exists();
        }

        return false;
    }
}
