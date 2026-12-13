<?php

namespace App\Http\Controllers;

use App\Services\BookingStatusPolicy;

use App\Services\AuditLogger;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BookingWorkflowController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit
    ) {
    }

    public function events(
        Request $request,
        int $bookingId
    ): JsonResponse {
        $booking = $this->booking($bookingId);

        $this->authorizeBooking(
            $request,
            $booking,
            'read'
        );

        $events = DB::table('booking_workflow_events as event')
            ->leftJoin(
                'users',
                'users.id',
                '=',
                'event.user_id'
            )
            ->where(
                'event.booking_id',
                $bookingId
            )
            ->orderByDesc('event.created_at')
            ->orderByDesc('event.id')
            ->get([
                'event.*',
                'users.name as actor_name',
            ])
            ->map(
                fn (object $event): array =>
                    $this->formatEvent($event)
            )
            ->values();

        return response()->json([
            'booking' => [
                'id' => (int) $booking->id,
                'booking_no' =>
                    $booking->booking_no ?? null,
                'status' =>
                    $booking->status ?? null,
            ],
            'events' => $events,
        ]);
    }
    // BOOKING_WORKFLOW_AGENT_TEAM_LEAD_DENY_V1_20261013
    private function authorizeWorkflowActionRole(
        Request $request
    ): void {
        $role =
            RbacService::normalizeRole(
                $request->user()?->role
            );

        abort_unless(
            in_array(
                $role,
                [
                    'Super Admin',
                    'Admin',
                    'Finance',
                    'Finance Team',
                ],
                true
            ),
            403,
            'Booking issue, cancellation and refund actions are restricted to authorised management and finance roles.'
        );
    }




    // ISSUE_BOOKING_CLIENT_TICKET_NUMBER_V1_2
    public function issue(
        Request $request,
        int $bookingId
    ): JsonResponse {

        $this->authorizeWorkflowActionRole(
            $request
        );

        $data = $request->validate([
            'issuance_date' => [
                'required',
                'date',
            ],
            'flight_supplier' => [
                'nullable',
                'string',
                'max:120',
            ],
            'supplier_reference' => [
                'nullable',
                'string',
                'max:120',
            ],
            'gds' => [
                'nullable',
                'string',
                'max:80',
            ],
            'pnr' => [
                'nullable',
                'string',
                'max:80',
            ],
            'client_ticket_number' => ['nullable', 'string', 'max:500'],
            'booking_note' => [
                'nullable',
                'string',
                'max:5000',
            ],
            'ticket_cost' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'supplier_payable' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'basic_cost' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'tax_cost' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'apc_cost' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'safi_cost' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'additional_expenses' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'bank_fee' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'card_fee' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'apc_payable' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'misc_fee' => [
                'nullable',
                'numeric',
                'min:0',
            ],
        ]);

        $result = DB::transaction(
            function () use (
                $request,
                $bookingId,
                $data
            ): array {
                $booking = DB::table('bookings')
                    ->where('id', $bookingId)
                    ->lockForUpdate()
                    ->first();

                abort_if(
                    ! $booking,
                    404,
                    'Booking not found.'
                );

                $this->authorizeBooking(
                    $request,
                    $booking,
                    'update'
                );

                $status = strtolower(
                    trim(
                        (string) (
                            $booking->status
                            ?? ''
                        )
                    )
                );

                // BOOKING_STATUS_WORKFLOW_POLICY_V1_20261007
                abort_if(
                    in_array(
                        $status,
                        BookingStatusPolicy::forBucket(
                            'cancelled'
                        ),
                        true
                    ),
                    422,
                    'Cancelled booking cannot be issued.'
                );

                abort_if(
                    in_array(
                        $status,
                        BookingStatusPolicy::forBucket(
                            'issued'
                        ),
                        true
                    ),
                    422,
                    'Booking is already issued or completed.'
                );

                $hasFlight = str_contains(
                    strtolower(
                        (string) (
                            $booking->services
                            ?? ''
                        )
                    ),
                    'flight'
                );

                $pnr = trim(
                    (string) (
                        $data['pnr']
                        ?? $booking->pnr
                        ?? ''
                    )
                );

                abort_if(
                    $hasFlight && $pnr === '',
                    422,
                    'PNR is required before issuing a flight booking.'
                );

                $before = (array) $booking;

                $allowed = [
                    'flight_supplier',
                    'supplier_reference',
                    'gds',
                    'pnr',
                    'client_ticket_number',
                    'booking_note',
                    'ticket_cost',
                    'supplier_payable',
                    'basic_cost',
                    'tax_cost',
                    'apc_cost',
                    'safi_cost',
                    'additional_expenses',
                    'bank_fee',
                    'card_fee',
                    'apc_payable',
                    'misc_fee',
                ];

                $columns = array_flip(
                    Schema::getColumnListing(
                        'bookings'
                    )
                );

                $updates = [];

                foreach ($allowed as $field) {
                    if (
                        array_key_exists($field, $data)
                        && isset($columns[$field])
                    ) {
                        $updates[$field] =
                            $data[$field];
                    }
                }

                $updates['status'] = 'Ticketed';

                if (isset($columns['updated_at'])) {
                    $updates['updated_at'] = now();
                }

                DB::table('bookings')
                    ->where('id', $bookingId)
                    ->update($updates);

                $after = (array) DB::table(
                    'bookings'
                )
                    ->where('id', $bookingId)
                    ->first();

                $bookingNo =
                    (string) (
                        $after['booking_no']
                        ?? '#'.$bookingId
                    );

                $actor =
                    trim(
                        (string) (
                            $request->user()?->name
                            ?? ''
                        )
                    )
                    ?: 'CRM User';

                $event = $this->recordEvent(
                    $request,
                    $bookingId,
                    'booking_issued',
                    $actor
                        .' issued '
                        .$bookingNo
                        .'.',
                    [
                        'issuance_date' =>
                            $data['issuance_date'],
                        'status_before' =>
                            $before['status']
                            ?? null,
                        'status_after' =>
                            'Ticketed',
                        'pnr' =>
                            $after['pnr']
                            ?? null,
                        'gds' =>
                            $after['gds']
                            ?? null,
                        'flight_supplier' =>
                            $after['flight_supplier']
                            ?? null,
                        'supplier_reference' =>
                            $after['supplier_reference']
                            ?? null,
                    ]
                );

                $this->audit->log(
                    $request,
                    'booking.workflow.issued',
                    'bookings',
                    $bookingId,
                    $before,
                    $after
                );

                return [
                    'booking' => $after,
                    'event' => $event,
                ];
            }
        );

        return response()->json([
            ...$result,
            'message' =>
                ($result['booking']['booking_no']
                    ?? 'Booking')
                .' issued successfully.',
        ]);
    }


    // BOOKING_REOPEN_ISSUED_V1_20260911
    public function reopenIssued(
        Request $request,
        int $bookingId
    ): JsonResponse {

        $this->authorizeWorkflowActionRole(
            $request
        );

        $data = $request->validate([
            'reason' => [
                'required',
                'string',
                'min:3',
                'max:2000',
            ],
        ]);

        $result = DB::transaction(
            function () use (
                $request,
                $bookingId,
                $data
            ): array {
                $booking = DB::table('bookings')
                    ->where('id', $bookingId)
                    ->lockForUpdate()
                    ->first();

                abort_unless(
                    $booking,
                    404,
                    'Booking not found.'
                );

                $this->authorizeBooking(
                    $request,
                    $booking,
                    'update'
                );

                $status = strtolower(
                    trim(
                        (string) (
                            $booking->status
                            ?? ''
                        )
                    )
                );

                abort_unless(
                    in_array(
                        $status,
                        [
                            'ticketed',
                            'issued',
                        ],
                        true
                    ),
                    422,
                    'Only an issued booking can be reopened.'
                );

                if (
                    Schema::hasTable(
                        'finance_booking_transactions'
                    )
                ) {
                    $activeRefundExists =
                        DB::table(
                            'finance_booking_transactions'
                        )
                            ->where(
                                'booking_id',
                                $bookingId
                            )
                            ->where(
                                'entry_type',
                                'customer_refund'
                            )
                            ->whereIn(
                                'status',
                                [
                                    'pending',
                                    'approved',
                                ]
                            )
                            ->exists();

                    abort_if(
                        $activeRefundExists,
                        422,
                        'This booking has an active refund. Void or resolve the refund before reopening the issued booking.'
                    );
                }

                $issueEvent = DB::table(
                    'booking_workflow_events'
                )
                    ->where(
                        'booking_id',
                        $bookingId
                    )
                    ->where(
                        'event_type',
                        'booking_issued'
                    )
                    ->orderByDesc('id')
                    ->first();

                $issuePayload = [];

                if (
                    $issueEvent
                    && filled(
                        $issueEvent->payload
                        ?? null
                    )
                ) {
                    $decoded = json_decode(
                        (string) $issueEvent->payload,
                        true
                    );

                    if (is_array($decoded)) {
                        $issuePayload = $decoded;
                    }
                }

                $restoreStatus = trim(
                    (string) (
                        $issuePayload[
                            'status_before'
                        ]
                        ?? ''
                    )
                );

                $invalidRestoreStatuses = [
                    '',
                    'ticketed',
                    'issued',
                    'completed',
                    'cancelled',
                    'canceled',
                ];

                if (
                    in_array(
                        strtolower(
                            $restoreStatus
                        ),
                        $invalidRestoreStatuses,
                        true
                    )
                ) {
                    $restoreStatus = 'Inquiry';
                }

                $before = (array) $booking;

                $updates = [
                    'status' =>
                        $restoreStatus,
                ];

                if (
                    Schema::hasColumn(
                        'bookings',
                        'updated_at'
                    )
                ) {
                    $updates['updated_at'] =
                        now();
                }

                DB::table('bookings')
                    ->where(
                        'id',
                        $bookingId
                    )
                    ->update($updates);

                $after = (array) DB::table(
                    'bookings'
                )
                    ->where(
                        'id',
                        $bookingId
                    )
                    ->first();

                $bookingNo = trim(
                    (string) (
                        $after['booking_no']
                        ?? ''
                    )
                );

                if ($bookingNo === '') {
                    $bookingNo =
                        '#'.$bookingId;
                }

                $actor = trim(
                    (string) (
                        $request->user()?->name
                        ?? ''
                    )
                ) ?: 'CRM User';

                $event = $this->recordEvent(
                    $request,
                    $bookingId,
                    'booking_issue_reopened',
                    $actor
                        .' cancelled issuance and reopened '
                        .$bookingNo
                        .'.',
                    [
                        'reason' =>
                            trim(
                                $data['reason']
                            ),

                        'status_before' =>
                            $before['status']
                            ?? null,

                        'status_after' =>
                            $restoreStatus,

                        'original_issue_event_id' =>
                            $issueEvent?->id,
                    ]
                );

                $this->audit->log(
                    $request,
                    'booking.workflow.issue_reopened',
                    'bookings',
                    $bookingId,
                    $before,
                    $after
                );

                return [
                    'booking' =>
                        $after,

                    'event' =>
                        $event,

                    'restored_status' =>
                        $restoreStatus,
                ];
            }
        );

        return response()->json([
            ...$result,

            'message' =>
                ($result['booking']['booking_no']
                    ?? 'Booking')
                .' reopened successfully. Booking editing and payments are available again.',
        ]);
    }


    public function cancel(
        Request $request,
        int $bookingId
    ): JsonResponse {

        $this->authorizeWorkflowActionRole(
            $request
        );

        $data = $request->validate([
            'cancellation_date' => [
                'required',
                'date',
            ],
            'feedback' => [
                'required',
                'string',
                'min:3',
                'max:3000',
            ],
        ]);

        $result = DB::transaction(
            function () use (
                $request,
                $bookingId,
                $data
            ): array {
                $booking = DB::table('bookings')
                    ->where('id', $bookingId)
                    ->lockForUpdate()
                    ->first();

                abort_if(
                    ! $booking,
                    404,
                    'Booking not found.'
                );

                $this->authorizeBooking(
                    $request,
                    $booking,
                    'update'
                );

                $status = strtolower(
                    trim(
                        (string) (
                            $booking->status
                            ?? ''
                        )
                    )
                );

                abort_if(
                    $status === 'cancelled',
                    422,
                    'Booking is already cancelled.'
                );

                abort_if(
                    in_array(
                        $status,
                        [
                            'ticketed',
                            'completed',
                        ],
                        true
                    ),
                    422,
                    'Issued booking cannot use normal cancellation. Use the refund workflow.'
                );

                $before = (array) $booking;

                $updates = [
                    'status' => 'Cancelled',
                ];

                if (
                    Schema::hasColumn(
                        'bookings',
                        'updated_at'
                    )
                ) {
                    $updates['updated_at'] = now();
                }

                DB::table('bookings')
                    ->where('id', $bookingId)
                    ->update($updates);

                $after = (array) DB::table(
                    'bookings'
                )
                    ->where('id', $bookingId)
                    ->first();

                $bookingNo =
                    (string) (
                        $after['booking_no']
                        ?? '#'.$bookingId
                    );

                $actor =
                    trim(
                        (string) (
                            $request->user()?->name
                            ?? ''
                        )
                    )
                    ?: 'CRM User';

                $event = $this->recordEvent(
                    $request,
                    $bookingId,
                    'booking_cancelled',
                    $actor
                        .' cancelled '
                        .$bookingNo
                        .'.',
                    [
                        'cancellation_date' =>
                            $data['cancellation_date'],
                        'feedback' =>
                            trim($data['feedback']),
                        'status_before' =>
                            $before['status']
                            ?? null,
                        'status_after' =>
                            'Cancelled',
                    ]
                );

                $this->audit->log(
                    $request,
                    'booking.workflow.cancelled',
                    'bookings',
                    $bookingId,
                    $before,
                    $after
                );

                return [
                    'booking' => $after,
                    'event' => $event,
                ];
            }
        );

        return response()->json([
            ...$result,
            'message' =>
                ($result['booking']['booking_no']
                    ?? 'Booking')
                .' cancelled successfully.',
        ]);
    }


    // PAYMENT_LINKED_REFUND_V2: Payment status and refund history.
    public function refundPayments(Request $request, int $bookingId): JsonResponse
    {
        $this->authorizeWorkflowActionRole($request);
        abort_unless(
            Schema::hasTable('booking_payment_rows')
            && Schema::hasTable('finance_booking_transactions')
            && Schema::hasColumn('finance_booking_transactions', 'booking_payment_row_id'),
            503,
            'Payment-linked refund ledger is unavailable.'
        );
        $booking = DB::table('bookings')->where('id', $bookingId)->first();
        abort_unless($booking, 404, 'Booking not found.');
        $this->authorizeBooking($request, $booking, 'update');

        $payments = DB::table('booking_payment_rows')
            ->where('booking_id', $bookingId)
            ->where('amount', '>', 0)
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get(['id', 'amount', 'method', 'payment_date', 'payment_reference']);

        $refunds = DB::table('finance_booking_transactions')
            ->where('booking_id', $bookingId)
            ->where('entry_type', 'customer_refund')
            ->orderByDesc('id')
            ->get([
                'id', 'booking_payment_row_id', 'amount', 'status',
                'transaction_date', 'payment_method', 'reference',
            ]);
        $ids = $payments->pluck('id')->map(fn ($id) => (int) $id)->all();
        $unlinked = $refunds->filter(fn ($refund) =>
            in_array((string) $refund->status, ['pending', 'approved'], true)
            && ! in_array((int) $refund->booking_payment_row_id, $ids, true)
        )->sum('amount');
        $data = $payments->map(function ($payment) use ($refunds): array {
            $related = $refunds->filter(fn ($refund) =>
                (int) $refund->booking_payment_row_id === (int) $payment->id
            );
            $approved = round((float) $related->where('status', 'approved')->sum('amount'), 2);
            $pending = round((float) $related->where('status', 'pending')->sum('amount'), 2);
            $original = round((float) $payment->amount, 2);
            $available = round(max(0, $original - $approved - $pending), 2);
            $status = $approved >= $original - 0.009
                ? 'Fully Refunded'
                : ($approved > 0.009 ? 'Partially Refunded' : 'Not Refunded');
            if ($pending > 0.009) {
                $status .= ' · Refund Pending Approval';
            }
            return [
                'id' => (int) $payment->id,
                'method' => (string) $payment->method,
                'payment_date' => $payment->payment_date,
                'reference' => $payment->payment_reference,
                'original_amount' => $original,
                'approved_refunded' => $approved,
                'pending_refunded' => $pending,
                'available' => $available,
                'status' => $status,
                'history' => $related->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'amount' => round((float) $r->amount, 2),
                    'date' => $r->transaction_date,
                    'status' => $r->status,
                    'method' => $r->payment_method,
                    'reference' => $r->reference,
                ])->values()->all(),
            ];
        })->values()->all();

        return response()->json([
            'payments' => $data,
            'unlinked_active_refunds' => round((float) $unlinked, 2),
            'approved_refunds_total' => round(
                (float) $refunds->where('status', 'approved')->sum('amount'), 2
            ),
        ]);
    }

    // BOOKING_REFUND_WORKFLOW_V2_20260911
    public function refund(
        Request $request,
        int $bookingId
    ): JsonResponse {

        $this->authorizeWorkflowActionRole(
            $request
        );

        abort_unless(
            Schema::hasColumn('finance_booking_transactions', 'booking_payment_row_id'),
            503,
            'Payment-linked refund ledger is unavailable.'
        );
        $data = $request->validate([
            'booking_payment_row_id' => ['required', 'integer', 'min:1'],
            'refund_date' => [
                'required',
                'date_format:Y-m-d',
            ],
            'amount' => [
                'required',
                'numeric',
                'gt:0',
                'max:999999999999.99',
            ],
            'payment_method' => [
                'required',
                'string',
                'max:80',
            ],
            'reference' => [
                'nullable',
                'string',
                'max:160',
            ],
            'reason' => [
                'required',
                'string',
                'min:3',
                'max:2000',
            ],
        ]);

        abort_unless(
            Schema::hasTable(
                'finance_booking_transactions'
            ),
            503,
            'Finance refund ledger is unavailable.'
        );

        $result = DB::transaction(
            function () use (
                $request,
                $bookingId,
                $data
            ): array {
                $booking = DB::table('bookings')
                    ->where('id', $bookingId)
                    ->lockForUpdate()
                    ->first();

                abort_unless(
                    $booking,
                    404,
                    'Booking not found.'
                );

                $this->authorizeBooking(
                    $request,
                    $booking,
                    'update'
                );

                $amount = round(
                    (float) $data['amount'],
                    2
                );

                $selectedPayment = DB::table('booking_payment_rows')
                    ->where('booking_id', $bookingId)
                    ->where('id', (int) $data['booking_payment_row_id'])
                    ->lockForUpdate()
                    ->first();
                abort_unless(
                    $selectedPayment && (float) $selectedPayment->amount > 0,
                    422,
                    'Select a valid received payment to refund.'
                );

                $paymentRowsPaid = 0.0;

                if (
                    Schema::hasTable(
                        'booking_payment_rows'
                    )
                ) {
                    $paymentRowsPaid = round(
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
                }

                $recordedPaid =
                    $paymentRowsPaid > 0.009
                        ? $paymentRowsPaid
                        : round(
                            (float) (
                                $booking->paid_amount
                                ?? 0
                            ),
                            2
                        );

                abort_if(
                    $recordedPaid <= 0.009,
                    422,
                    'No recorded customer payment is available to refund.'
                );

                $existingRefunds = round(
                    (float) DB::table(
                        'finance_booking_transactions'
                    )
                        ->where(
                            'booking_id',
                            $bookingId
                        )
                        ->where(
                            'entry_type',
                            'customer_refund'
                        )
                        ->whereIn(
                            'status',
                            [
                                'pending',
                                'approved',
                            ]
                        )
                        ->sum('amount'),
                    2
                );

                $remainingRefundable = round(
                    max(
                        0,
                        $recordedPaid
                            - $existingRefunds
                    ),
                    2
                );

                abort_if(
                    $remainingRefundable <= 0.009,
                    422,
                    'This booking has no remaining refundable customer payment.'
                );

                abort_if(
                    $amount
                        > $remainingRefundable + 0.009,
                    422,
                    'Refund amount exceeds the remaining refundable amount of £'
                        .number_format(
                            $remainingRefundable,
                            2,
                            '.',
                            ''
                        )
                        .'.'
                );

                // Pending requests reserve funds; voided requests release them.
                $unlinkedRefundExists = DB::table('finance_booking_transactions')
                    ->where('booking_id', $bookingId)
                    ->where('entry_type', 'customer_refund')
                    ->whereIn('status', ['pending', 'approved'])
                    ->whereNull('booking_payment_row_id')
                    ->exists();
                abort_if(
                    $unlinkedRefundExists,
                    422,
                    'An earlier refund has no linked payment. Resolve it in Finance before requesting another refund.'
                );

                $alreadyReservedForPayment = round(
                    (float) DB::table('finance_booking_transactions')
                        ->where('booking_id', $bookingId)
                        ->where('entry_type', 'customer_refund')
                        ->where('booking_payment_row_id', (int) $selectedPayment->id)
                        ->whereIn('status', ['pending', 'approved'])
                        ->sum('amount'), 2
                );
                $availableForPayment = round(
                    max(0, (float) $selectedPayment->amount - $alreadyReservedForPayment), 2
                );
                abort_if(
                    $amount > $availableForPayment + 0.009,
                    422,
                    'This payment has only £'.number_format($availableForPayment, 2, '.', '').' refundable.'
                );

                $reference = trim(
                    (string) (
                        $data['reference']
                        ?? ''
                    )
                );

                if ($reference !== '') {
                    $duplicateReference =
                        DB::table(
                            'finance_booking_transactions'
                        )
                            ->where(
                                'booking_id',
                                $bookingId
                            )
                            ->whereRaw(
                                'LOWER(COALESCE(reference, "")) = ?',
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
                        'This transaction reference already exists for this booking.'
                    );
                }

                $bookingNo = trim(
                    (string) (
                        $booking->booking_no
                        ?? ''
                    )
                );

                if ($bookingNo === '') {
                    $bookingNo =
                        '#'.$bookingId;
                }


                // TASK79: Immediate refund only for active Finance ID 12.
                $finance12Immediate =
                    (int) ($request->user()?->id ?? 0) === 12
                    && RbacService::normalizeRole(
                        $request->user()?->role
                    ) === 'Finance Team'
                    && strcasecmp(
                        (string) ($request->user()?->status ?? ''),
                        'Active'
                    ) === 0;

                $refundId = DB::table(
                    'finance_booking_transactions'
                )->insertGetId([
                    'booking_id' =>
                        $bookingId,

                    'booking_payment_row_id' =>
                        (int) $selectedPayment->id,

                    'entry_type' =>
                        'customer_refund',

                    'direction' =>
                        'debit',

                    'amount' =>
                        $amount,

                    'transaction_date' =>
                        $data['refund_date'],

                    'payment_method' =>
                        trim(
                            $data['payment_method']
                        ),

                    'reference' =>
                        $reference !== ''
                            ? $reference
                            : null,

                    'description' =>
                        'Customer refund for '
                        .$bookingNo,

                    'notes' =>
                        trim(
                            $data['reason']
                        ),

                    'currency' =>
                        'GBP',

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

                $refund = (array) DB::table(
                    'finance_booking_transactions'
                )
                    ->where(
                        'id',
                        $refundId
                    )
                    ->first();

                $actor = trim(
                    (string) (
                        $request->user()?->name
                        ?? ''
                    )
                ) ?: 'CRM User';

                $event = $this->recordEvent(
                    $request,
                    $bookingId,
                    'booking_refund_requested',
                    $actor
                        .' requested a £'
                        .number_format(
                            $amount,
                            2,
                            '.',
                            ''
                        )
                        .' refund for '
                        .$bookingNo
                        .'.',
                    [
                        'finance_transaction_id' =>
                            $refundId,

                        'booking_payment_row_id' =>
                            (int) $selectedPayment->id,

                        'refund_date' =>
                            $data['refund_date'],

                        'amount' =>
                            $amount,

                        'payment_method' =>
                            trim(
                                $data['payment_method']
                            ),

                        'reference' =>
                            $reference !== ''
                                ? $reference
                                : null,

                        'reason' =>
                            trim(
                                $data['reason']
                            ),

                        'status' =>
                            $finance12Immediate ? 'approved' : 'pending',
                        'recorded_paid' =>
                            $recordedPaid,

                        'remaining_before' =>
                            $remainingRefundable,

                        'remaining_after' =>
                            round(
                                $remainingRefundable
                                    - $amount,
                                2
                            ),
                    ]
                );

                $this->audit->log(
                    $request,
                    'booking.workflow.refund_requested',
                    'finance_booking_transactions',
                    $refundId,
                    null,
                    $refund
                );

                return [
                    'booking' =>
                        (array) $booking,

                    'refund' =>
                        $refund,

                    'event' =>
                        $event,
                ];
            }
        );

        return response()->json([
            ...$result,
            'message' =>
                ($result['refund']['status'] === 'approved'
                    ? 'Refund approved and recorded. Net received updated in Finance.'
                    : 'Refund request created. Admin or Super Admin approval is required in Finance Transactions.'),
        ], 201);
    }


    private function recordEvent(
        Request $request,
        int $bookingId,
        string $eventType,
        string $message,
        array $payload
    ): array {
        $id = DB::table(
            'booking_workflow_events'
        )->insertGetId([
            'booking_id' => $bookingId,
            'user_id' =>
                $request->user()?->id,
            'event_type' => $eventType,
            'message' => $message,
            'payload' => json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
            ),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $event = DB::table(
            'booking_workflow_events as event'
        )
            ->leftJoin(
                'users',
                'users.id',
                '=',
                'event.user_id'
            )
            ->where(
                'event.id',
                $id
            )
            ->first([
                'event.*',
                'users.name as actor_name',
            ]);

        return $this->formatEvent($event);
    }

    private function formatEvent(
        object $event
    ): array {
        $payload = $event->payload ?? null;

        if (is_string($payload)) {
            $decoded = json_decode(
                $payload,
                true
            );

            $payload = is_array($decoded)
                ? $decoded
                : [];
        }

        return [
            'id' => (int) $event->id,
            'booking_id' =>
                (int) $event->booking_id,
            'user_id' =>
                $event->user_id !== null
                    ? (int) $event->user_id
                    : null,
            'actor_name' =>
                $event->actor_name
                ?? null,
            'event_type' =>
                $event->event_type,
            'message' =>
                $event->message,
            'payload' =>
                is_array($payload)
                    ? $payload
                    : [],
            'created_at' =>
                $event->created_at,
        ];
    }

    private function booking(
        int $bookingId
    ): object {
        $booking = DB::table('bookings')
            ->where('id', $bookingId)
            ->first();

        abort_if(
            ! $booking,
            404,
            'Booking not found.'
        );

        return $booking;
    }

    private function authorizeBooking(
        Request $request,
        object $booking,
        string $action
    ): void {
        $role = RbacService::normalizeRole(
            $request->user()?->role
        );

        $financeAccess = in_array(
            $role,
            [
                'Super Admin',
                'Admin',
                'Finance',
                'Finance Team',
            ],
            true
        );

        $allowed =
            $financeAccess
            || RbacService::can(
                $role,
                'bookings',
                $action
            );

        abort_unless(
            $allowed,
            403,
            'You do not have permission to perform this booking action.'
        );

        if ($role !== 'Agent') {
            return;
        }

        $user = $request->user();

        abort_unless(
            $user,
            403,
            'Authenticated user required.'
        );

        $ownedByName =
            filled(
                $booking->agent_name
                ?? null
            )
            && strcasecmp(
                trim(
                    (string) $booking->agent_name
                ),
                trim(
                    (string) $user->name
                )
            ) === 0;

        $ownedByLead =
            ! empty($booking->lead_id)
            && DB::table('crm_leads')
                ->where(
                    'id',
                    $booking->lead_id
                )
                ->where(
                    'assigned_agent_id',
                    $user->id
                )
                ->exists();

        $ownedById = false;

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
                Schema::hasColumn(
                    'bookings',
                    $column
                )
                && (int) (
                    $booking->{$column}
                    ?? 0
                ) === (int) $user->id
            ) {
                $ownedById = true;
                break;
            }
        }

        abort_unless(
            $ownedByName
            || $ownedByLead
            || $ownedById,
            403,
            'This booking belongs to another agent.'
        );
    }
}
