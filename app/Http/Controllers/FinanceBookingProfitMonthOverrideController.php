<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanceBookingProfitMonthOverrideController extends Controller
{
    private const ROLES = [
        'Super Admin',
        'Admin',
        'Finance',
        'Finance Team',
    ];

    public function lookup(Request $request): JsonResponse
    {
        $this->authorizeUser($request);

        $data = $request->validate([
            'booking_no' => 'required|string|max:80',
        ]);

        return response()->json(
            $this->payload(
                $this->booking(
                    $data['booking_no']
                )
            )
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeUser($request);

        $data = $request->validate([
            'booking_no' =>
                'required|string|max:80',

            'reporting_month' =>
                'required|date_format:Y-m',

            'reason' =>
                'required|string|min:5|max:1000',
        ]);

        $booking =
            $this->booking(
                $data['booking_no']
            );

        $issue =
            $this->activeIssue(
                (int) $booking->id
            );

        $actualMonth =
            substr(
                $issue['date'],
                0,
                7
            );

        $targetMonth =
            $data['reporting_month'];

        // PROFIT_MONTH_OVERRIDE_ANY_MONTH_V1_20260915
        // Finance may assign the booking to any selected reporting month.


        $this->assertMonthEditable(
            $actualMonth,
            (string) $booking->agent_name
        );

        $this->assertMonthEditable(
            $targetMonth,
            (string) $booking->agent_name
        );

        $existing =
            DB::table(
                'finance_booking_profit_month_overrides'
            )
                ->where(
                    'booking_id',
                    $booking->id
                )
                ->first();

        DB::transaction(
            function () use (
                $request,
                $booking,
                $issue,
                $actualMonth,
                $targetMonth,
                $data,
                $existing
            ): void {
                $now = now();

                $values = [
                    'reporting_month' =>
                        $targetMonth.'-01',

                    'original_issue_date' =>
                        $issue['date'],

                    'original_issue_month' =>
                        $actualMonth,

                    'reason' =>
                        trim($data['reason']),

                    'is_active' =>
                        true,

                    'updated_by' =>
                        $request->user()?->id,

                    'cleared_by' =>
                        null,

                    'cleared_at' =>
                        null,

                    'updated_at' =>
                        $now,
                ];

                if ($existing) {
                    DB::table(
                        'finance_booking_profit_month_overrides'
                    )
                        ->where(
                            'booking_id',
                            $booking->id
                        )
                        ->update($values);
                } else {
                    DB::table(
                        'finance_booking_profit_month_overrides'
                    )
                        ->insert([
                            ...$values,

                            'booking_id' =>
                                $booking->id,

                            'created_by' =>
                                $request->user()?->id,

                            'created_at' =>
                                $now,
                        ]);
                }

                DB::table(
                    'booking_workflow_events'
                )->insert([
                    'booking_id' =>
                        $booking->id,

                    'user_id' =>
                        $request->user()?->id,

                    'event_type' =>
                        'profit_month_override',

                    'message' =>
                        'Agent profit reporting month overridden.',

                    'payload' =>
                        json_encode([
                            'actual_issue_date' =>
                                $issue['date'],

                            'actual_issue_month' =>
                                $actualMonth,

                            'reporting_month' =>
                                $targetMonth,

                            'reason' =>
                                trim($data['reason']),

                            'issue_event_id' =>
                                $issue['event_id'],
                        ]),

                    'created_at' =>
                        $now,

                    'updated_at' =>
                        $now,
                ]);
            }
        );

        return response()->json([
            ...$this->payload($booking),

            'message' =>
                $booking->booking_no
                .' assigned to '
                .$targetMonth
                .' for Agent Profit reporting. Actual issue date remains '
                .$issue['date']
                .'.',
        ]);
    }

    private function authorizeUser(
        Request $request
    ): void {
        $role =
            RbacService::normalizeRole(
                $request->user()?->role
            );

        abort_unless(
            in_array(
                $role,
                self::ROLES,
                true
            ),
            403
        );
    }

    private function booking(
        string $bookingNo
    ): object {
        $booking =
            DB::table('bookings')
                ->whereNull('deleted_at')
                ->whereRaw(
                    'UPPER(TRIM(booking_no)) = ?',
                    [
                        strtoupper(
                            trim($bookingNo)
                        ),
                    ]
                )
                ->first([
                    'id',
                    'booking_no',
                    'customer_name',
                    'agent_name',
                    'status',
                ]);

        abort_unless(
            $booking,
            404,
            'Booking reference not found.'
        );

        return $booking;
    }

    private function activeIssue(
        int $bookingId
    ): array {
        $event =
            DB::table(
                'booking_workflow_events'
            )
                ->where(
                    'booking_id',
                    $bookingId
                )
                ->whereIn(
                    'event_type',
                    [
                        'booking_issued',
                        'booking_issue_reopened',
                        'booking_cancelled',
                    ]
                )
                ->orderByDesc('id')
                ->first([
                    'id',
                    'event_type',
                    'payload',
                    'created_at',
                ]);

        abort_unless(
            $event
            && $event->event_type === 'booking_issued',
            422,
            'Only a currently issued booking can receive this override.'
        );

        $payload =
            json_decode(
                (string) $event->payload,
                true
            );

        if (! is_array($payload)) {
            $payload = [];
        }

        $date =
            trim(
                (string) (
                    $payload['issuance_date']
                    ?? ''
                )
            );

        if (
            ! preg_match(
                '/^\d{4}-\d{2}-\d{2}$/',
                $date
            )
        ) {
            $date =
                Carbon::parse(
                    $event->created_at
                )->toDateString();
        }

        return [
            'event_id' =>
                (int) $event->id,

            'date' =>
                $date,
        ];
    }

    private function assertMonthEditable(
        string $month,
        string $agentName
    ): void {
        if (
            ! Schema::hasTable(
                'finance_agent_profit_sheets'
            )
        ) {
            return;
        }

        $locked =
            DB::table(
                'finance_agent_profit_sheets'
            )
                ->whereDate(
                    'report_month',
                    $month.'-01'
                )
                ->whereRaw(
                    'LOWER(TRIM(agent_name)) = ?',
                    [
                        strtolower(
                            trim($agentName)
                        ),
                    ]
                )
                ->whereIn(
                    'status',
                    [
                        'submitted',
                        'approved',
                    ]
                )
                ->first([
                    'sheet_no',
                    'status',
                ]);

        // PROFIT_MONTH_OVERRIDE_NULL_LOCK_FIX_V1_20260914
        if ($locked) {
            abort(
                409,
                'Agent Profit sheet '
                .$locked->sheet_no
                .' is already '
                .$locked->status
                .'.'
            );
        }
    }

    private function payload(
        object $booking
    ): array {
        $override =
            DB::table(
                'finance_booking_profit_month_overrides'
            )
                ->where(
                    'booking_id',
                    $booking->id
                )
                ->where(
                    'is_active',
                    true
                )
                ->first();

        $issue = null;

        try {
            $issue =
                $this->activeIssue(
                    (int) $booking->id
                );
        } catch (\Throwable) {
            $issue = null;
        }

        return [
            'booking' => [
                'id' =>
                    (int) $booking->id,

                'booking_no' =>
                    $booking->booking_no,

                'customer_name' =>
                    $booking->customer_name,

                'agent_name' =>
                    $booking->agent_name,

                'status' =>
                    $booking->status,
            ],

            'issue' =>
                $issue,

            'override' =>
                $override
                    ? [
                        'reporting_month' =>
                            substr(
                                (string) $override
                                    ->reporting_month,
                                0,
                                7
                            ),

                        'original_issue_date' =>
                            $override
                                ->original_issue_date,

                        'reason' =>
                            $override->reason,
                    ]
                    : null,
        ];
    }
}
