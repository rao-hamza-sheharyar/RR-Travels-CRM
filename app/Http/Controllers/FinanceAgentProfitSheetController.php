<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class FinanceAgentProfitSheetController extends Controller
{
    private const FINANCE_ROLES = [
        'Super Admin',
        'Admin',
        'Finance',
        'Finance Team',
    ];

    private const APPROVER_ROLES = [
        'Super Admin',
        'Admin',
    ];

    private const REPORT_AGENTS = [
        'shaun' => 'Shaun',
        'sam' => 'Sam',
        'john' => 'John',
        'zoya' => 'Zoya',
    ];

    private const CANCELLED_STATUSES = [
        'cancelled',
        'canceled',
        'void',
        'voided',
        'rejected',
        'refunded',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'status' => ['nullable', 'in:all,draft,submitted,approved,rejected'],
        ]);

        $query = DB::table('finance_agent_profit_sheets')
            ->whereIn('agent_key', array_keys(self::REPORT_AGENTS))
            ->orderByDesc('report_month')
            ->orderBy('agent_name');

        if (! empty($filters['month'])) {
            [$from] = $this->monthBounds($filters['month']);
            $query->whereDate('report_month', $from->toDateString());
        }

        if (
            ! empty($filters['status'])
            && $filters['status'] !== 'all'
        ) {
            $query->where('status', $filters['status']);
        }

        $sheets = $query
            ->limit(240)
            ->get()
            ->map(fn (object $sheet): array => $this->sheetPayload($sheet))
            ->values();

        return response()->json([
            'data' => $sheets,
            'agents' => $this->agentOptions($filters['month'] ?? null),
            'permissions' => $this->permissions($request),
            'policy' => [
                'profit_basis' => 'booked_sales',
                'sales_priority' => [
                    'total_amount',
                    'sale_price',
                    'passenger_total',
                ],
                'cost_priority' => [
                    'ticket_cost',
                    'basic_tax_apc_safi_total',
                    'supplier_payable',
                    'visa_supplier_payable',
                    'visa_basic_tax_apc_safi_total',
                ],
                'additional_costs' => [
                    'additional_expenses',
                    'bank_fee',
                    'card_fee',
                    'apc_payable',
                    'misc_fee',
                ],
                'zero_cost_is_incomplete' => true,
                'approval_requires_complete_costs' => true,
            ],
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $data = $this->validatedSelection($request);
        $agent = $this->resolveAgent($data['agent_key']);
        $snapshot = $this->calculateSnapshot($data['month'], $agent);

        return response()->json([
            'data' => $snapshot,
            'permissions' => $this->permissions($request),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'agent_key' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $agent = $this->resolveAgent($data['agent_key']);
        $snapshot = $this->calculateSnapshot($data['month'], $agent);

        abort_if(
            $snapshot['summary']['booking_count'] === 0,
            422,
            'No bookings exist for this agent and month.'
        );

        $sheetId = DB::transaction(function () use ($request, $data, $agent, $snapshot): int {
            [$reportMonth] = $this->monthBounds($data['month']);

            $existing = DB::table('finance_agent_profit_sheets')
                ->whereDate('report_month', $reportMonth->toDateString())
                ->where('agent_key', $agent['key'])
                ->lockForUpdate()
                ->first();

            abort_if(
                $existing && in_array($existing->status, ['submitted', 'approved'], true),
                422,
                'Submitted or approved sheets cannot be regenerated.'
            );

            $timestamp = now();
            $values = [
                'report_month' => $reportMonth->toDateString(),
                'agent_key' => $agent['key'],
                'agent_user_id' => $agent['user_id'],
                'agent_name' => $agent['name'],
                'status' => 'draft',
                ...$this->summaryColumns($snapshot['summary']),
                'currency' => 'GBP',
                'source_checksum' => $snapshot['source_checksum'],
                'notes' => $data['notes'] ?? null,
                'submitted_by' => null,
                'submitted_at' => null,
                'approved_by' => null,
                'approved_at' => null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
                'updated_at' => $timestamp,
            ];

            if ($existing) {
                $sheetId = (int) $existing->id;

                DB::table('finance_agent_profit_sheets')
                    ->where('id', $sheetId)
                    ->update($values);

                DB::table('finance_agent_profit_sheet_lines')
                    ->where('sheet_id', $sheetId)
                    ->delete();
            } else {
                $sheetId = DB::table('finance_agent_profit_sheets')
                    ->insertGetId([
                        'sheet_no' => $this->nextSheetNumber($data['month']),
                        ...$values,
                        'created_by' => $request->user()?->id,
                        'created_at' => $timestamp,
                    ]);
            }

            $this->insertLines($sheetId, $snapshot['lines'], $timestamp);
            $this->recordEvent(
                $sheetId,
                $existing ? 'regenerated' : 'generated',
                $existing?->status,
                'draft',
                $request,
                $existing
                    ? 'Draft regenerated from current booking records.'
                    : 'Monthly agent profit sheet generated.',
                ['source_checksum' => $snapshot['source_checksum']]
            );

            return $sheetId;
        });

        return response()->json([
            'message' => 'Agent profit sheet draft generated.',
            'data' => $this->loadSheet($sheetId, true),
        ], 201);
    }

    public function show(Request $request, int $sheetId): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        return response()->json([
            'data' => $this->loadSheet($sheetId, true),
            'permissions' => $this->permissions($request),
        ]);
    }

    public function submit(Request $request, int $sheetId): JsonResponse
    {
        $this->authorizeFinance($request);
        $sheet = $this->sheet($sheetId);

        abort_unless(
            in_array($sheet->status, ['draft', 'rejected'], true),
            422,
            'Only Draft or Rejected sheets can be submitted.'
        );
        $this->assertReady($sheet);
        $this->assertFresh($sheet);

        DB::transaction(function () use ($request, $sheet): void {
            DB::table('finance_agent_profit_sheets')
                ->where('id', $sheet->id)
                ->update([
                    'status' => 'submitted',
                    'submitted_by' => $request->user()?->id,
                    'submitted_at' => now(),
                    'rejected_by' => null,
                    'rejected_at' => null,
                    'rejection_reason' => null,
                    'updated_at' => now(),
                ]);

            $this->recordEvent(
                (int) $sheet->id,
                'submitted',
                $sheet->status,
                'submitted',
                $request,
                'Finance Team submitted the sheet for Admin approval.'
            );
        });

        return response()->json([
            'message' => 'Agent profit sheet submitted to Admin.',
            'data' => $this->loadSheet($sheetId, true),
        ]);
    }

    public function approve(Request $request, int $sheetId): JsonResponse
    {
        $this->authorizeApprover($request);
        $sheet = $this->sheet($sheetId);

        abort_unless(
            $sheet->status === 'submitted',
            422,
            'Only Submitted sheets can be approved.'
        );
        $this->assertReady($sheet);
        $this->assertFresh($sheet);

        DB::transaction(function () use ($request, $sheet): void {
            DB::table('finance_agent_profit_sheets')
                ->where('id', $sheet->id)
                ->update([
                    'status' => 'approved',
                    'approved_by' => $request->user()?->id,
                    'approved_at' => now(),
                    'updated_at' => now(),
                ]);

            $this->recordEvent(
                (int) $sheet->id,
                'approved',
                'submitted',
                'approved',
                $request,
                'Admin approved the monthly agent profit sheet.'
            );
        });

        return response()->json([
            'message' => 'Agent profit sheet approved.',
            'data' => $this->loadSheet($sheetId, true),
        ]);
    }

    public function reject(Request $request, int $sheetId): JsonResponse
    {
        $this->authorizeApprover($request);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $sheet = $this->sheet($sheetId);

        abort_unless(
            $sheet->status === 'submitted',
            422,
            'Only Submitted sheets can be rejected.'
        );

        DB::transaction(function () use ($request, $sheet, $data): void {
            DB::table('finance_agent_profit_sheets')
                ->where('id', $sheet->id)
                ->update([
                    'status' => 'rejected',
                    'rejected_by' => $request->user()?->id,
                    'rejected_at' => now(),
                    'rejection_reason' => $data['reason'],
                    'updated_at' => now(),
                ]);

            $this->recordEvent(
                (int) $sheet->id,
                'rejected',
                'submitted',
                'rejected',
                $request,
                $data['reason']
            );
        });

        return response()->json([
            'message' => 'Agent profit sheet returned to Finance Team.',
            'data' => $this->loadSheet($sheetId, true),
        ]);
    }

    public function pdf(Request $request, int $sheetId)
    {
        $this->authorizeFinance($request);
        $sheet = $this->loadSheet($sheetId, true);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'landscape');
        $pdf->loadHtml(
            view(
                'finance.agent-profit-sheet',
                ['sheet' => $sheet]
            )->render()
        );
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'
                . $this->downloadName($sheet, 'pdf')
                . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function csv(Request $request, int $sheetId)
    {
        $this->authorizeFinance($request);
        $sheet = $this->loadSheet($sheetId, true);

        return response()->streamDownload(function () use ($sheet): void {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");

            fputcsv($stream, ['Agent Profit Sheet', $sheet['sheet_no']]);
            fputcsv($stream, ['Month', $sheet['month']]);
            fputcsv($stream, ['Agent', $this->csvCell($sheet['agent_name'])]);
            fputcsv($stream, ['Status', strtoupper($sheet['status'])]);
            fputcsv($stream, []);
            fputcsv($stream, [
                'Booking Ref',
                'Booking Date',
                'Services',
                'Status',
                'Sale',
                'Paid',
                'Balance',
                'Cost of Sale',
                'Additional Costs',
                'Profit',
                'Data State',
            ]);

            foreach ($sheet['lines'] as $line) {
                fputcsv($stream, [
                    $this->csvCell($line['booking_no']),
                    $line['booking_date'],
                    $this->csvCell($line['services']),
                    $this->csvCell($line['booking_status']),
                    $line['sale_amount'],
                    $line['paid_amount'],
                    $line['balance_amount'],
                    $line['cost_of_sale'],
                    $line['additional_costs'],
                    $line['gross_profit'] ?? '',
                    $this->csvCell(
                        $line['exclusion_reason']
                        ?? $line['cost_issue']
                        ?? 'Complete'
                    ),
                ]);
            }

            fputcsv($stream, []);
            fputcsv($stream, ['Total Sales', $sheet['summary']['sales_total']]);
            fputcsv($stream, ['Total Paid', $sheet['summary']['paid_total']]);
            fputcsv($stream, ['Total Balance', $sheet['summary']['balance_total']]);
            fputcsv($stream, ['Complete Cost', $sheet['summary']['cost_total']]);
            fputcsv($stream, ['Additional Costs', $sheet['summary']['additional_cost_total']]);
            fputcsv($stream, ['Approved Profit Basis', $sheet['summary']['gross_profit_total']]);
            fputcsv($stream, ['Incomplete Bookings', $sheet['summary']['incomplete_count']]);

            fclose($stream);
        }, $this->downloadName($sheet, 'csv'), [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }


    // FINANCE_MONTHLY_GROSS_PROFIT_XLSX_V1_20260911
    public function xlsx(Request $request)
    {
        $this->authorizeFinance($request);

        $selection =
            $this->validatedSelection(
                $request
            );

        $agent =
            $this->resolveAgent(
                $selection['agent_key']
            );

        $report =
            $this->grossProfitExcelReportWithOverrides(
                $selection['month'],
                $agent
            );

        $path =
            app(
                \App\Services\FinanceGrossProfitXlsxService::class
            )->create($report);

        $safeAgent =
            trim(
                preg_replace(
                    '/[^A-Za-z0-9]+/',
                    '-',
                    (string) $agent['name']
                )
                ?? 'agent',
                '-'
            );

        return response()
            ->download(
                $path,
                'RR-Travels-Gross-Profit-'
                    .(
                        $safeAgent !== ''
                            ? $safeAgent
                            : 'Agent'
                    )
                    .'-'
                    .$selection['month']
                    .'.xlsx',
                [
                    'Content-Type' =>
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',

                    'X-Content-Type-Options' =>
                        'nosniff',
                ]
            )
            ->deleteFileAfterSend(
                true
            );
    }

    private function grossProfitExcelReportWithOverrides(
        string $month,
        array $agent
    ): array {
        $report =
            $this->grossProfitExcelReport(
                $month,
                $agent
            );

        if (
            ! \Illuminate\Support\Facades\Schema::hasTable(
                'finance_booking_profit_month_overrides'
            )
        ) {
            return $report;
        }

        $overrides =
            DB::table(
                'finance_booking_profit_month_overrides as override'
            )
                ->join(
                    'bookings',
                    'bookings.id',
                    '=',
                    'override.booking_id'
                )
                ->where(
                    'override.is_active',
                    true
                )
                ->whereNull(
                    'bookings.deleted_at'
                )
                ->whereRaw(
                    'LOWER(TRIM(bookings.agent_name)) = ?',
                    [
                        strtolower(
                            trim(
                                (string) $agent['name']
                            )
                        ),
                    ]
                )
                ->get([
                    'override.booking_id',
                    'override.reporting_month',
                    'override.original_issue_date',
                    'override.original_issue_month',
                    'override.reason',
                    'bookings.booking_no',
                ]);

        if ($overrides->isEmpty()) {
            return $report;
        }

        $awayBookingNos =
            $overrides
                ->filter(
                    fn (object $row): bool =>
                        substr(
                            (string) $row->reporting_month,
                            0,
                            7
                        ) !== $month
                )
                ->pluck('booking_no')
                ->map(
                    fn ($bookingNo): string =>
                        (string) $bookingNo
                )
                ->values()
                ->all();

        $issuedRows =
            array_values(
                array_filter(
                    $report['issued']
                    ?? [],
                    fn (array $row): bool =>
                        ! in_array(
                            (string) (
                                $row['booking_no']
                                ?? ''
                            ),
                            $awayBookingNos,
                            true
                        )
                )
            );

        $targetOverrides =
            $overrides
                ->filter(
                    fn (object $row): bool =>
                        substr(
                            (string) $row->reporting_month,
                            0,
                            7
                        ) === $month
                )
                ->values();

        $sourceReports = [];

        foreach (
            $targetOverrides
            as $override
        ) {
            $sourceMonth =
                (string) $override
                    ->original_issue_month;

            if (
                ! isset(
                    $sourceReports[
                        $sourceMonth
                    ]
                )
            ) {
                $sourceReports[
                    $sourceMonth
                ] =
                    $this->grossProfitExcelReport(
                        $sourceMonth,
                        $agent
                    );
            }

            $bookingNo =
                (string) $override
                    ->booking_no;

            $sourceRow =
                collect(
                    $sourceReports[
                        $sourceMonth
                    ]['issued']
                    ?? []
                )
                    ->first(
                        fn (array $row): bool =>
                            (string) (
                                $row['booking_no']
                                ?? ''
                            ) === $bookingNo
                    );

            if (! $sourceRow) {
                throw new \RuntimeException(
                    'Profit Month Override could not resolve issued booking '
                    .$bookingNo
                    .' in its actual issue month '
                    .$sourceMonth
                    .'.'
                );
            }

            $sourceRow['source'] =
                'profit_month_override';

            $sourceRow[
                'profit_attribution_month'
            ] =
                $month;

            $sourceRow[
                'profit_attribution_original_issue_date'
            ] =
                $override
                    ->original_issue_date;

            $sourceRow[
                'profit_attribution_reason'
            ] =
                $override->reason;

            $issuedRows =
                array_values(
                    array_filter(
                        $issuedRows,
                        fn (array $row): bool =>
                            (string) (
                                $row['booking_no']
                                ?? ''
                            ) !== $bookingNo
                    )
                );

            $issuedRows[] =
                $sourceRow;
        }

        $cancelledRows =
            $report['cancelled']
            ?? [];

        $issuedProfit =
            round(
                array_sum(
                    array_map(
                        fn (array $row): float =>
                            (float) (
                                $row['profit']
                                ?? 0
                            ),
                        $issuedRows
                    )
                ),
                2
            );

        $cancelledProfit =
            round(
                array_sum(
                    array_map(
                        fn (array $row): float =>
                            (float) (
                                $row['profit']
                                ?? 0
                            ),
                        $cancelledRows
                    )
                ),
                2
            );

        $report['issued'] =
            $issuedRows;

        $report['summary'] =
            $report['summary']
            ?? [];

        $report['summary']['issued_count'] =
            count($issuedRows);

        $report['summary']['cancelled_count'] =
            count($cancelledRows);

        $report['summary']['issued_profit'] =
            $issuedProfit;

        $report['summary']['issued_profit_total'] =
            $issuedProfit;

        $report['summary']['cancelled_profit'] =
            $cancelledProfit;

        $report['summary']['cancelled_profit_total'] =
            $cancelledProfit;

        $report['summary']['total_gross_profit'] =
            round(
                $issuedProfit
                + $cancelledProfit
                + (float) ($report['summary']['refund_only_profit'] ?? 0),
                2
            );

        $report['summary'][
            'profit_month_override_count'
        ] =
            $targetOverrides->count();

        if (
            $targetOverrides->isNotEmpty()
        ) {
            $report['warnings'] =
                array_values(
                    array_merge(
                        $report['warnings']
                        ?? [],
                        [
                            $targetOverrides->count()
                            .' issued booking(s) included by Agent Profit Month Override. Actual issue dates remain unchanged.',
                        ]
                    )
                );
        }

        return $report;
    }

    private function grossProfitExcelReport(
        string $month,
        array $agent
    ): array {
        [$from, $to] =
            $this->monthBounds(
                $month
            );

        $fromDate =
            $from->toDateString();

        $toDate =
            $to->toDateString();

        $agentName =
            (string) $agent['name'];

        $events =
            DB::table(
                'booking_workflow_events as event'
            )
                ->join(
                    'bookings as booking',
                    'booking.id',
                    '=',
                    'event.booking_id'
                )
                ->whereNull(
                    'booking.deleted_at'
                )
                ->whereRaw(
                    'LOWER(TRIM(booking.agent_name)) = ?',
                    [
                        strtolower(
                            $agentName
                        ),
                    ]
                )
                ->whereIn(
                    'event.event_type',
                    [
                        'booking_issued',
                        'booking_cancelled',
                        'booking_issue_reopened',
                    ]
                )
                ->orderBy(
                    'event.id'
                )
                ->get([
                    'event.id',
                    'event.booking_id',
                    'event.event_type',
                    'event.payload',
                    'event.created_at',
                ]);

        $reopenedIssueIds = [];
        $anyIssueBookingIds = [];
        $anyCancelBookingIds = [];

        foreach (
            $events
            as $event
        ) {
            $bookingId =
                (int) $event->booking_id;

            if (
                $event->event_type
                === 'booking_issued'
            ) {
                $anyIssueBookingIds[
                    $bookingId
                ] = true;
            }

            if (
                $event->event_type
                === 'booking_cancelled'
            ) {
                $anyCancelBookingIds[
                    $bookingId
                ] = true;
            }

            if (
                $event->event_type
                === 'booking_issue_reopened'
            ) {
                $payload =
                    $this->grossProfitEventPayload(
                        $event
                    );

                $issueEventId =
                    (int) (
                        $payload[
                            'original_issue_event_id'
                        ]
                        ?? 0
                    );

                if (
                    $issueEventId > 0
                ) {
                    $reopenedIssueIds[
                        $issueEventId
                    ] = true;
                }
            }
        }

        $issueEvents = [];
        $cancelEvents = [];

        foreach (
            $events
            as $event
        ) {
            $bookingId =
                (int) $event->booking_id;

            if (
                $event->event_type
                    === 'booking_issued'
                && ! isset(
                    $reopenedIssueIds[
                        (int) $event->id
                    ]
                )
            ) {
                $date =
                    $this->grossProfitEventDate(
                        $event,
                        'issuance_date'
                    );

                if (
                    $this->grossProfitDateInRange(
                        $date,
                        $fromDate,
                        $toDate
                    )
                ) {
                    $issueEvents[
                        $bookingId
                    ] = [
                        'id' =>
                            (int) $event->id,

                        'date' =>
                            $date,

                        'payload' =>
                            $this->grossProfitEventPayload(
                                $event
                            ),

                        'source' =>
                            'workflow',
                    ];
                }
            }

            if (
                $event->event_type
                === 'booking_cancelled'
            ) {
                $date =
                    $this->grossProfitEventDate(
                        $event,
                        'cancellation_date'
                    );

                if (
                    $this->grossProfitDateInRange(
                        $date,
                        $fromDate,
                        $toDate
                    )
                ) {
                    $cancelEvents[
                        $bookingId
                    ] = [
                        'id' =>
                            (int) $event->id,

                        'date' =>
                            $date,

                        'payload' =>
                            $this->grossProfitEventPayload(
                                $event
                            ),

                        'source' =>
                            'workflow',
                    ];
                }
            }
        }


        // Report approved refunds for enquiry bookings that never
        // entered the issued/cancelled workflow.
        // No booking status or workflow event is modified.
        $refundOnlyHistory =
            DB::table('finance_booking_transactions as refund')
                ->join(
                    'bookings as booking',
                    'booking.id',
                    '=',
                    'refund.booking_id'
                )
                ->whereNull('booking.deleted_at')
                ->whereRaw(
                    'LOWER(TRIM(booking.agent_name)) = ?',
                    [strtolower(trim($agentName))]
                )
                ->where('booking.status', 'Inquiry')
                ->where('refund.entry_type', 'customer_refund')
                ->where('refund.status', 'approved')
                ->whereNotNull('refund.approved_at')
                ->where('refund.approved_at', '<=', $toDate.' 23:59:59')
                ->orderBy('refund.approved_at')
                ->orderBy('refund.id')
                ->get([
                    'refund.booking_id',
                    'refund.amount',
                    'refund.approved_at',
                ])
                ->groupBy('booking_id');

        foreach ($refundOnlyHistory as $refundBookingId => $history) {
            $refundBookingId = (int) $refundBookingId;

            // The normal workflow must remain the only basis for
            // issued or cancelled booking profit.
            if (
                isset($anyIssueBookingIds[$refundBookingId])
                || isset($anyCancelBookingIds[$refundBookingId])
            ) {
                continue;
            }

            $thisMonth = $history->filter(
                static function ($refund) use ($fromDate, $toDate): bool {
                    $date = substr(
                        (string) $refund->approved_at,
                        0,
                        10
                    );

                    return $date >= $fromDate && $date <= $toDate;
                }
            );

            if ($thisMonth->isEmpty()) {
                continue;
            }

            $firstDate = substr(
                (string) $history->first()->approved_at,
                0,
                10
            );

            $lastDate = substr(
                (string) $thisMonth->last()->approved_at,
                0,
                10
            );

            $cancelEvents[$refundBookingId] = [
                'id' => 0,
                'date' => $lastDate,
                'payload' => [],
                'source' => 'refund_only',
                'refund_first_month' =>
                    $firstDate >= $fromDate
                    && $firstDate <= $toDate,
                'refund_month_amount' => round(
                    (float) $thisMonth->sum('amount'),
                    2
                ),
            ];
        }

        $eventBookingIds =
            array_values(
                array_unique(
                    array_merge(
                        array_keys(
                            $issueEvents
                        ),
                        array_keys(
                            $cancelEvents
                        )
                    )
                )
            );

        $bookings =
            DB::table(
                'bookings'
            )
                ->whereNull(
                    'deleted_at'
                )
                ->where(
                    'booking_no',
                    'not like',
                    'LEGACY-%'
                )
                ->whereRaw(
                    'LOWER(TRIM(agent_name)) = ?',
                    [
                        strtolower(
                            $agentName
                        ),
                    ]
                )
                ->where(
                    function (
                        $query
                    ) use (
                        $fromDate,
                        $toDate,
                        $eventBookingIds
                    ): void {
                        $query
                            ->whereBetween(
                                'booking_date',
                                [
                                    $fromDate,
                                    $toDate,
                                ]
                            );

                        if (
                            $eventBookingIds
                            !== []
                        ) {
                            $query
                                ->orWhereIn(
                                    'id',
                                    $eventBookingIds
                                );
                        }
                    }
                )
                ->get([
                    'id',
                    'booking_no',
                    'booking_date',
                    'agent_name',
                    'booking_brand',
                    'customer_name',
                    'services',
                    'status',
                    'destination',
                    'destination_airport',
                    'pax',
                    'flight_supplier',
                    'supplier_reference',
                    'sale_price',
                    'total_amount',
                    'passenger_total',
                    'paid_amount',
                    'ticket_cost',
                    'supplier_payable',
                    'visa_supplier_payable',
                    'visa_basic_cost',
                    'visa_tax_cost',
                    'visa_apc_cost',
                    'visa_safi_cost',
                    'basic_cost',
                    'tax_cost',
                    'apc_cost',
                    'safi_cost',
                    'additional_expenses',
                    'bank_fee',
                    'card_fee',
                    'apc_payable',
                    'misc_fee',
                    'updated_at',
                ]);

        foreach (
            $bookings
            as $booking
        ) {
            $bookingId =
                (int) $booking->id;

            $bookingDate =
                substr(
                    (string) $booking->booking_date,
                    0,
                    10
                );

            if (
                ! $this->grossProfitDateInRange(
                    $bookingDate,
                    $fromDate,
                    $toDate
                )
            ) {
                continue;
            }

            $status =
                strtolower(
                    trim(
                        (string) $booking->status
                    )
                );

            if (
                in_array(
                    $status,
                    [
                        'ticketed',
                        'issued',
                        'completed',
                    ],
                    true
                )
                && ! isset(
                    $anyIssueBookingIds[
                        $bookingId
                    ]
                )
            ) {
                $issueEvents[
                    $bookingId
                ] = [
                    'id' =>
                        0,

                    'date' =>
                        $bookingDate,

                    'payload' =>
                        [],

                    'source' =>
                        'historical_booking_date',
                ];
            }

            if (
                in_array(
                    $status,
                    [
                        'cancelled',
                        'canceled',
                    ],
                    true
                )
                && ! isset(
                    $anyCancelBookingIds[
                        $bookingId
                    ]
                )
            ) {
                $cancelEvents[
                    $bookingId
                ] = [
                    'id' =>
                        0,

                    'date' =>
                        $bookingDate,

                    'payload' =>
                        [],

                    'source' =>
                        'historical_booking_date',
                ];
            }
        }

        $reportBookingIds =
            array_values(
                array_unique(
                    array_merge(
                        array_keys(
                            $issueEvents
                        ),
                        array_keys(
                            $cancelEvents
                        )
                    )
                )
            );

        $bookingsById =
            $bookings->keyBy(
                fn (
                    object $booking
                ): int =>
                    (int) $booking->id
            );

        $paymentTotals =
            collect();

        $refundTotals =
            collect();

        $passengerCounts =
            collect();

        if (
            $reportBookingIds !== []
        ) {
            $paymentTotals =
                DB::table(
                    'booking_payment_rows'
                )
                    ->whereIn(
                        'booking_id',
                        $reportBookingIds
                    )
                    ->selectRaw(
                        'booking_id, SUM(amount) as total_amount'
                    )
                    ->groupBy(
                        'booking_id'
                    )
                    ->pluck(
                        'total_amount',
                        'booking_id'
                    );

            $refundTotals =
                DB::table(
                    'finance_booking_transactions'
                )
                    ->whereIn(
                        'booking_id',
                        $reportBookingIds
                    )
                    ->where(
                        'entry_type',
                        'customer_refund'
                    )
                    ->where(
                        'status',
                        'approved'
                    )
                    ->selectRaw(
                        'booking_id, SUM(amount) as total_amount'
                    )
                    ->groupBy(
                        'booking_id'
                    )
                    ->pluck(
                        'total_amount',
                        'booking_id'
                    );

            $passengerCounts =
                DB::table(
                    'booking_passengers'
                )
                    ->whereIn(
                        'booking_id',
                        $reportBookingIds
                    )
                    ->selectRaw(
                        'booking_id, COUNT(*) as total_pax'
                    )
                    ->groupBy(
                        'booking_id'
                    )
                    ->pluck(
                        'total_pax',
                        'booking_id'
                    );
        }

        $sameMonthCancelled =
            array_fill_keys(
                array_keys(
                    $cancelEvents
                ),
                true
            );

        $issuedRows = [];
        $cancelledRows = [];

        foreach (
            $issueEvents
            as $bookingId => $event
        ) {
            if (
                isset(
                    $sameMonthCancelled[
                        $bookingId
                    ]
                )
            ) {
                continue;
            }

            $booking =
                $bookingsById->get(
                    (int) $bookingId
                );

            if (! $booking) {
                continue;
            }

            $line =
                $this->bookingLine(
                    $booking
                );

            $sale =
                round(
                    (float) (
                        $line[
                            'sale_amount'
                        ]
                        ?? 0
                    ),
                    2
                );

            $supplierCost =
                round(
                    (float) (
                        $line[
                            'cost_of_sale'
                        ]
                        ?? 0
                    ),
                    2
                );

            $additionalCost =
                round(
                    (float) (
                        $line[
                            'additional_costs'
                        ]
                        ?? 0
                    ),
                    2
                );

            $costComplete =
                (bool) (
                    $line[
                        'cost_complete'
                    ]
                    ?? false
                );

            $payload =
                $event['payload'];

            $issuedRows[] = [
                'date' =>
                    $event['date'],

                'agent_name' =>
                    $agentName,

                'booking_no' =>
                    (string) $booking->booking_no,

                'supplier_reference' =>
                    trim(
                        (string) (
                            $payload[
                                'supplier_reference'
                            ]
                            ?? $booking
                                ->supplier_reference
                            ?? ''
                        )
                    ),

                'customer_name' =>
                    (string) (
                        $booking
                            ->customer_name
                        ?? ''
                    ),

                'destination' =>
                    $this->grossProfitDestination(
                        $booking
                    ),

                'pax' =>
                    $this->grossProfitPax(
                        $booking,
                        (int) (
                            $passengerCounts[
                                $bookingId
                            ]
                            ?? 0
                        )
                    ),

                'sale_price' =>
                    $sale,

                'supplier_cost' =>
                    $supplierCost,

                'additional_cost' =>
                    $additionalCost,

                'profit' =>
                    $costComplete
                        ? round(
                            $sale
                                - $supplierCost
                                - $additionalCost,
                            2
                        )
                        : null,

                'supplier_name' =>
                    trim(
                        (string) (
                            $payload[
                                'flight_supplier'
                            ]
                            ?? $booking
                                ->flight_supplier
                            ?? ''
                        )
                    ),

                'brand' =>
                    trim(
                        (string) (
                            $booking
                                ->booking_brand
                            ?? ''
                        )
                    ),

                'source' =>
                    $event['source'],
            ];
        }

        foreach (
            $cancelEvents
            as $bookingId => $event
        ) {
            $booking =
                $bookingsById->get(
                    (int) $bookingId
                );

            if (! $booking) {
                continue;
            }

            $line =
                $this->bookingLine(
                    $booking
                );

            $supplierCost =
                round(
                    (float) (
                        $line[
                            'cost_of_sale'
                        ]
                        ?? 0
                    ),
                    2
                );

            $additionalCost =
                round(
                    (float) (
                        $line[
                            'additional_costs'
                        ]
                        ?? 0
                    ),
                    2
                );

            $receivedFromRows =
                round(
                    (float) (
                        $paymentTotals[
                            $bookingId
                        ]
                        ?? 0
                    ),
                    2
                );

            $amountReceived =
                $receivedFromRows > 0.009
                    ? $receivedFromRows
                    : round(
                        (float) (
                            $booking
                                ->paid_amount
                            ?? 0
                        ),
                        2
                    );

            $amountRefunded =
                round(
                    (float) (
                        $refundTotals[
                            $bookingId
                        ]
                        ?? 0
                    ),
                    2
                );


            // First refund month recognises retained booking money
            // less recorded costs. Subsequent refund months record
            // only that month's additional refund adjustment.
            if (($event['source'] ?? '') === 'refund_only') {
                if (! ($event['refund_first_month'] ?? false)) {
                    $amountReceived = 0.0;
                    $supplierCost = 0.0;
                    $additionalCost = 0.0;
                }

                $amountRefunded = round(
                    (float) ($event['refund_month_amount'] ?? 0),
                    2
                );
            }

            $cancelledRows[] = [
                'date' =>
                    $event['date'],

                'agent_name' =>
                    $agentName,

                'booking_no' =>
                    (string) $booking->booking_no,

                'supplier_reference' =>
                    trim(
                        (string) (
                            $booking
                                ->supplier_reference
                            ?? ''
                        )
                    ),

                'customer_name' =>
                    (string) (
                        $booking
                            ->customer_name
                        ?? ''
                    ),

                'destination' =>
                    $this->grossProfitDestination(
                        $booking
                    ),

                'pax' =>
                    $this->grossProfitPax(
                        $booking,
                        (int) (
                            $passengerCounts[
                                $bookingId
                            ]
                            ?? 0
                        )
                    ),

                'amount_received' =>
                    $amountReceived,

                'amount_refunded' =>
                    $amountRefunded,

                'supplier_cost' =>
                    $supplierCost,

                'additional_cost' =>
                    $additionalCost,

                'profit' =>
                    round(
                        $amountReceived
                            - $amountRefunded
                            - $supplierCost
                            - $additionalCost,
                        2
                    ),

                'supplier_name' =>
                    trim(
                        (string) (
                            $booking
                                ->flight_supplier
                            ?? ''
                        )
                    ),

                'brand' =>
                    trim(
                        (string) (
                            $booking
                                ->booking_brand
                            ?? ''
                        )
                    ),

                'source' =>
                    $event['source'],
            ];
        }


        // Refund-only records are not booking cancellations.
        $refundOnlyRows = array_values(
            array_filter(
                $cancelledRows,
                static fn (array $row): bool =>
                    ($row['source'] ?? '') === 'refund_only'
            )
        );

        $cancelledRows = array_values(
            array_filter(
                $cancelledRows,
                static fn (array $row): bool =>
                    ($row['source'] ?? '') !== 'refund_only'
            )
        );

        // FINANCE_GROSS_PROFIT_LEGACY_HYBRID_V2_20260911
        $legacyRows =
            $this->legacyGrossProfitRows(
                $month,
                $agentName
            );

        $issuedRows =
            array_merge(
                $issuedRows,
                $legacyRows['issued']
            );

        $cancelledRows =
            array_merge(
                $cancelledRows,
                $legacyRows['cancelled']
            );


        // Avoid counting a booking already represented by a
        // legacy issued/cancelled row in this report.
        $existingRefs = array_fill_keys(
            array_merge(
                array_column($issuedRows, 'booking_no'),
                array_column($cancelledRows, 'booking_no')
            ),
            true
        );

        $refundOnlyRows = array_values(
            array_filter(
                $refundOnlyRows,
                static fn (array $row): bool =>
                    ! isset($existingRefs[$row['booking_no']])
            )
        );

        usort(
            $issuedRows,
            fn (
                array $left,
                array $right
            ): int =>
                [
                    $left['date'],
                    $left['booking_no'],
                ]
                <=>
                [
                    $right['date'],
                    $right['booking_no'],
                ]
        );

        usort(
            $cancelledRows,
            fn (
                array $left,
                array $right
            ): int =>
                [
                    $left['date'],
                    $left['booking_no'],
                ]
                <=>
                [
                    $right['date'],
                    $right['booking_no'],
                ]
        );

        $allRows =
            array_merge(
                $issuedRows,
                $cancelledRows,
                $refundOnlyRows
            );

        $brands =
            array_values(
                array_unique(
                    array_filter(
                        array_map(
                            fn (
                                array $row
                            ): string =>
                                trim(
                                    (string) (
                                        $row[
                                            'brand'
                                        ]
                                        ?? ''
                                    )
                                ),
                            $allRows
                        )
                    )
                )
            );

        $suppliers =
            array_values(
                array_unique(
                    array_filter(
                        array_map(
                            fn (
                                array $row
                            ): string =>
                                trim(
                                    (string) (
                                        $row[
                                            'supplier_name'
                                        ]
                                        ?? ''
                                    )
                                ),
                            $allRows
                        )
                    )
                )
            );

        $missingCostRefs =
            array_values(
                array_map(
                    fn (
                        array $row
                    ): string =>
                        (string) $row[
                            'booking_no'
                        ],

                    array_filter(
                        $issuedRows,
                        fn (
                            array $row
                        ): bool =>
                            $row[
                                'profit'
                            ] === null
                    )
                )
            );

        $historicalFallbackCount =
            count(
                array_filter(
                    $allRows,
                    fn (
                        array $row
                    ): bool =>
                        (
                            $row[
                                'source'
                            ]
                            ?? ''
                        )
                        ===
                        'historical_booking_date'
                )
            );

        $issuedProfit =
            round(
                array_sum(
                    array_map(
                        fn (
                            array $row
                        ): float =>
                            $row[
                                'profit'
                            ] === null
                                ? 0.0
                                : (float) $row[
                                    'profit'
                                ],
                        $issuedRows
                    )
                ),
                2
            );

        $cancelledProfit =
            round(
                array_sum(
                    array_map(
                        fn (
                            array $row
                        ): float =>
                            (float) (
                                $row[
                                    'profit'
                                ]
                                ?? 0
                            ),
                        $cancelledRows
                    )
                ),
                2
            );


        $refundOnlyProfit = round(
            array_sum(
                array_map(
                    static fn (array $row): float =>
                        (float) ($row['profit'] ?? 0),
                    $refundOnlyRows
                )
            ),
            2
        );

        return [
            'month' =>
                $month,

            'from' =>
                $fromDate,

            'to' =>
                $toDate,

            'generated_at' =>
                now(
                    'Europe/London'
                )->toDateString(),

            'agent_name' =>
                $agentName,

            'brand' =>
                count(
                    $brands
                ) === 1
                    ? $brands[0]
                    : 'RR Travels',

            'supplier' =>
                count(
                    $suppliers
                ) === 1
                    ? $suppliers[0]
                    : (
                        count(
                            $suppliers
                        ) > 1
                            ? 'Multiple Suppliers'
                            : 'Not recorded'
                    ),

            'issued' =>
                $issuedRows,

            'cancelled' =>
                $cancelledRows,

            'refund_only' =>
                $refundOnlyRows,

            'summary' => [
                'issued_profit' =>
                    $issuedProfit,

                'cancelled_profit' =>
                    $cancelledProfit,

                'refund_only_profit' =>
                    $refundOnlyProfit,

                'total_gross_profit' =>
                    round(
                        $issuedProfit
                            + $cancelledProfit
                            + $refundOnlyProfit,
                        2
                    ),

                'missing_cost_booking_refs' =>
                    $missingCostRefs,

                'historical_fallback_count' =>
                    $historicalFallbackCount,
            ],
        ];
    }

    // FINANCE_GROSS_PROFIT_ARCHIVE_SOURCE_V3_20260911
    private function legacyGrossProfitRows(
        string $month,
        string $agentName
    ): array {
        [$from, $to] =
            $this->monthBounds(
                $month
            );

        $fromDate =
            $from->toDateString();

        $toDate =
            $to->toDateString();

        $archives =
            DB::table(
                'legacy_booking_archives'
            )
                ->whereIn(
                    'source_key',
                    [
                        'rrnewpanel',
                        'rrpanel',
                    ]
                )
                ->whereRaw(
                    'LOWER(TRIM(agent_name)) = ?',
                    [
                        strtolower(
                            trim(
                                $agentName
                            )
                        ),
                    ]
                )
                ->get([
                    'source_key',
                    'legacy_booking_no',
                    'booking_status',
                    'customer_name',
                    'agent_name',
                    'brand',
                    'supplier',
                    'destination_airport',
                    'archive_json',
                ]);

        $issuedRows = [];
        $cancelledRows = [];

        foreach (
            $archives
            as $archiveRow
        ) {
            $archive =
                json_decode(
                    (string) $archiveRow
                        ->archive_json,
                    true
                );

            if (! is_array($archive)) {
                continue;
            }

            $booking =
                is_array(
                    $archive['booking']
                    ?? null
                )
                    ? $archive['booking']
                    : [];

            $related =
                is_array(
                    $archive['related']
                    ?? null
                )
                    ? $archive['related']
                    : [];

            $bookingNo =
                (int) (
                    $archiveRow
                        ->legacy_booking_no
                    ?? $booking[
                        'bkg_no'
                    ]
                    ?? 0
                );

            if ($bookingNo <= 0) {
                continue;
            }

            $status =
                strtolower(
                    trim(
                        (string) (
                            $booking[
                                'bkg_status'
                            ]
                            ?? $archiveRow
                                ->booking_status
                            ?? ''
                        )
                    )
                );

            $issued =
                in_array(
                    $status,
                    [
                        'issued',
                        'ticketed',
                    ],
                    true
                );

            $cancelled =
                in_array(
                    $status,
                    [
                        'cancelled',
                        'canceled',
                    ],
                    true
                );

            if (
                ! $issued
                && ! $cancelled
            ) {
                continue;
            }

            $activityDate =
                $issued
                    ? substr(
                        (string) (
                            $booking[
                                'clr_date'
                            ]
                            ?? ''
                        ),
                        0,
                        10
                    )
                    : substr(
                        (string) (
                            $booking[
                                'cnl_date'
                            ]
                            ?? ''
                        ),
                        0,
                        10
                    );

            if (
                ! $this
                    ->grossProfitDateInRange(
                        $activityDate,
                        $fromDate,
                        $toDate
                    )
            ) {
                continue;
            }

            $passengers =
                collect(
                    $this
                        ->legacyArchiveRecords(
                            $related,
                            'passenger',
                            $bookingNo
                        )
                )
                    ->unique(
                        function (
                            array $row
                        ): string {
                            if (
                                isset(
                                    $row['p_id']
                                )
                            ) {
                                return 'id:'
                                    .$row[
                                        'p_id'
                                    ];
                            }

                            return 'row:'
                                .md5(
                                    json_encode(
                                        $row
                                    )
                                    ?: ''
                                );
                        }
                    )
                    ->values();

            $transactions =
                collect(
                    $this
                        ->legacyArchiveRecords(
                            $related,
                            'transaction',
                            $bookingNo
                        )
                )
                    ->unique(
                        function (
                            array $row
                        ): string {
                            if (
                                isset(
                                    $row[
                                        'trans_cnt'
                                    ]
                                )
                            ) {
                                return 'cnt:'
                                    .$row[
                                        'trans_cnt'
                                    ];
                            }

                            return 'row:'
                                .md5(
                                    json_encode(
                                        $row
                                    )
                                    ?: ''
                                );
                        }
                    )
                    ->values();

            $pax =
                $passengers->count();

            $passengerSale =
                round(
                    $passengers->sum(
                        function (
                            array $row
                        ): float {
                            return
                                (float) (
                                    $row[
                                        'p_basic'
                                    ]
                                    ?? 0
                                )
                                + (float) (
                                    $row[
                                        'p_tax'
                                    ]
                                    ?? 0
                                )
                                + (float) (
                                    $row[
                                        'p_bookingfee'
                                    ]
                                    ?? 0
                                )
                                + (float) (
                                    $row[
                                        'p_cardcharges'
                                    ]
                                    ?? 0
                                )
                                + (float) (
                                    $row[
                                        'p_others'
                                    ]
                                    ?? 0
                                )
                                + (float) (
                                    $row[
                                        'p_hotel'
                                    ]
                                    ?? 0
                                )
                                + (float) (
                                    $row[
                                        'p_cab'
                                    ]
                                    ?? 0
                                );
                        }
                    ),
                    2
                );

            $customerReceipts = 0.0;
            $ticketSale = 0.0;
            $customerRefunds = 0.0;
            $supplierPurchase = 0.0;
            $issuedProfit = 0.0;
            $cancelledProfit = 0.0;

            $hasIssuedProfit = false;
            $hasCancelledProfit = false;
            $hasLedgerRefund = false;

            foreach (
                $transactions
                as $transaction
            ) {
                $head =
                    strtolower(
                        trim(
                            (string) (
                                $transaction[
                                    'trans_head'
                                ]
                                ?? ''
                            )
                        )
                    );

                $byTo =
                    strtolower(
                        trim(
                            (string) (
                                $transaction[
                                    'trans_by_to'
                                ]
                                ?? ''
                            )
                        )
                    );

                $type =
                    strtolower(
                        trim(
                            (string) (
                                $transaction[
                                    'trans_type'
                                ]
                                ?? ''
                            )
                        )
                    );

                $description =
                    strtolower(
                        trim(
                            (string) (
                                $transaction[
                                    'trans_description'
                                ]
                                ?? ''
                            )
                        )
                    );

                $amount =
                    (float) (
                        $transaction[
                            'trans_amount'
                        ]
                        ?? 0
                    );

                if (
                    $head === 'customer'
                    && $type === 'cr'
                ) {
                    $customerReceipts +=
                        $amount;
                }

                if (
                    $head === 'customer'
                    && $type === 'dr'
                    && $byTo
                        === 'air ticket sales'
                ) {
                    $ticketSale +=
                        $amount;
                }

                if (
                    $head === 'customer'
                    && $type === 'dr'
                    && $byTo
                        !== 'air ticket sales'
                ) {
                    $customerRefunds +=
                        $amount;

                    $hasLedgerRefund =
                        true;
                }

                if (
                    $head
                        === 'air ticket purchases'
                    && $type === 'dr'
                ) {
                    $supplierPurchase +=
                        $amount;
                }

                if (
                    $head === 'p&l account'
                    && $type === 'cr'
                    && str_contains(
                        $description,
                        'profit on tickets issuance'
                    )
                ) {
                    $issuedProfit +=
                        $amount;

                    $hasIssuedProfit =
                        true;
                }

                if (
                    $head === 'p&l account'
                    && $type === 'cr'
                    && str_contains(
                        $description,
                        'profit on cancelled file'
                    )
                ) {
                    $cancelledProfit +=
                        $amount;

                    $hasCancelledProfit =
                        true;
                }
            }

            $customerReceipts =
                round(
                    $customerReceipts,
                    2
                );

            $ticketSale =
                round(
                    $ticketSale,
                    2
                );

            $customerRefunds =
                round(
                    $customerRefunds,
                    2
                );

            $supplierPurchase =
                round(
                    $supplierPurchase,
                    2
                );

            $issuedProfit =
                round(
                    $issuedProfit,
                    2
                );

            $cancelledProfit =
                round(
                    $cancelledProfit,
                    2
                );

            $supplierFallback =
                round(
                    (float) (
                        $booking[
                            'cost_basic'
                        ]
                        ?? 0
                    )
                    + (float) (
                        $booking[
                            'cost_tax'
                        ]
                        ?? 0
                    )
                    + (float) (
                        $booking[
                            'cost_apc'
                        ]
                        ?? 0
                    )
                    + (float) (
                        $booking[
                            'cost_safi'
                        ]
                        ?? 0
                    )
                    + (float) (
                        $booking[
                            'cost_misc'
                        ]
                        ?? 0
                    ),
                    2
                );

            $additionalFallback =
                round(
                    (float) (
                        $booking[
                            'cost_postage'
                        ]
                        ?? 0
                    )
                    + (float) (
                        $booking[
                            'cost_cardverfication'
                        ]
                        ?? 0
                    )
                    + (float) (
                        $booking[
                            'cost_cardcharges'
                        ]
                        ?? 0
                    )
                    + (float) (
                        $booking[
                            'cost_bank_charges_internal'
                        ]
                        ?? 0
                    ),
                    2
                );

            $supplierCost =
                $supplierPurchase > 0.009
                    ? $supplierPurchase
                    : $supplierFallback;

            $destination =
                trim(
                    (string) (
                        $booking[
                            'flt_destinationairport'
                        ]
                        ?? $archiveRow
                            ->destination_airport
                        ?? ''
                    )
                );

            if (
                preg_match_all(
                    '/\b([A-Z]{3})\b/i',
                    $destination,
                    $matches
                ) > 0
                && ! empty(
                    $matches[1]
                )
            ) {
                $destination =
                    strtoupper(
                        (string) end(
                            $matches[1]
                        )
                    );
            }

            $common = [
                'agent_name' =>
                    (string) (
                        $booking[
                            'bkg_agent'
                        ]
                        ?? $archiveRow
                            ->agent_name
                        ?? $agentName
                    ),

                'booking_no' =>
                    (string) $bookingNo,

                'supplier_reference' =>
                    trim(
                        (string) (
                            $booking[
                                'bkg_supplier_reference'
                            ]
                            ?? ''
                        )
                    ),

                'customer_name' =>
                    trim(
                        (string) (
                            $booking[
                                'cst_name'
                            ]
                            ?? $archiveRow
                                ->customer_name
                            ?? ''
                        )
                    ),

                'destination' =>
                    $destination,

                'pax' =>
                    $pax,

                'supplier_name' =>
                    trim(
                        (string) (
                            $booking[
                                'sup_name'
                            ]
                            ?? $archiveRow
                                ->supplier
                            ?? ''
                        )
                    ),

                'brand' =>
                    trim(
                        (string) (
                            $booking[
                                'bkg_brandname'
                            ]
                            ?? $archiveRow
                                ->brand
                            ?? 'RR Travels'
                        )
                    ),

                'source' =>
                    'legacy_archive:'
                    .(
                        $archiveRow
                            ->source_key
                        ?? ''
                    ),
            ];

            if ($issued) {
                $sale =
                    $ticketSale > 0.009
                        ? $ticketSale
                        : $passengerSale;

                if (
                    $hasIssuedProfit
                ) {
                    $additionalCost =
                        round(
                            $sale
                            - $supplierCost
                            - $issuedProfit,
                            2
                        );

                    $profit =
                        $issuedProfit;
                } else {
                    $additionalCost =
                        $additionalFallback;

                    $profit =
                        round(
                            $sale
                            - $supplierCost
                            - $additionalCost,
                            2
                        );
                }

                $issuedRows[] = [
                    ...$common,

                    'date' =>
                        $activityDate,

                    'sale_price' =>
                        round(
                            $sale,
                            2
                        ),

                    'supplier_cost' =>
                        round(
                            $supplierCost,
                            2
                        ),

                    'additional_cost' =>
                        round(
                            $additionalCost,
                            2
                        ),

                    'profit' =>
                        round(
                            $profit,
                            2
                        ),
                ];

                continue;
            }

            $fieldRefund =
                round(
                    (float) (
                        $booking[
                            'cnl_amountrefunded'
                        ]
                        ?? 0
                    ),
                    2
                );

            $refund =
                $hasLedgerRefund
                    ? $customerRefunds
                    : $fieldRefund;

            $additionalCost =
                $additionalFallback;

            if (
                $hasCancelledProfit
            ) {
                $supplierCost =
                    round(
                        $customerReceipts
                        - $refund
                        - $additionalCost
                        - $cancelledProfit,
                        2
                    );

                $profit =
                    $cancelledProfit;
            } else {
                $profit =
                    round(
                        $customerReceipts
                        - $refund
                        - $supplierCost
                        - $additionalCost,
                        2
                    );
            }

            $cancelledRows[] = [
                ...$common,

                'date' =>
                    $activityDate,

                'amount_received' =>
                    round(
                        $customerReceipts,
                        2
                    ),

                'amount_refunded' =>
                    round(
                        $refund,
                        2
                    ),

                'supplier_cost' =>
                    round(
                        $supplierCost,
                        2
                    ),

                'additional_cost' =>
                    round(
                        $additionalCost,
                        2
                    ),

                'profit' =>
                    round(
                        $profit,
                        2
                    ),
            ];
        }

        return [
            'issued' =>
                $issuedRows,

            'cancelled' =>
                $cancelledRows,
        ];
    }

    private function legacyArchiveRecords(
        array $node,
        string $type,
        int $bookingNo
    ): array {
        $rows = [];

        if (
            $type === 'passenger'
            && isset(
                $node['bkg_no']
            )
            && (int) $node[
                'bkg_no'
            ] === $bookingNo
            && (
                array_key_exists(
                    'p_id',
                    $node
                )
                || array_key_exists(
                    'p_basic',
                    $node
                )
            )
        ) {
            $rows[] = $node;
        }

        if (
            $type === 'transaction'
            && isset(
                $node['trans_ref']
            )
            && (int) $node[
                'trans_ref'
            ] === $bookingNo
            && array_key_exists(
                'trans_amount',
                $node
            )
            && array_key_exists(
                'trans_type',
                $node
            )
        ) {
            $rows[] = $node;
        }

        foreach (
            $node
            as $value
        ) {
            if (! is_array($value)) {
                continue;
            }

            $rows =
                array_merge(
                    $rows,
                    $this
                        ->legacyArchiveRecords(
                            $value,
                            $type,
                            $bookingNo
                        )
                );
        }

        return $rows;
    }

    private function grossProfitEventPayload(
        object $event
    ): array {
        if (
            blank(
                $event->payload
                ?? null
            )
        ) {
            return [];
        }

        $payload =
            json_decode(
                (string) $event->payload,
                true
            );

        return is_array(
            $payload
        )
            ? $payload
            : [];
    }

    private function grossProfitEventDate(
        object $event,
        string $payloadKey
    ): string {
        $payload =
            $this->grossProfitEventPayload(
                $event
            );

        $date =
            trim(
                (string) (
                    $payload[
                        $payloadKey
                    ]
                    ?? ''
                )
            );

        if (
            preg_match(
                '/^\d{4}-\d{2}-\d{2}$/',
                $date
            ) === 1
        ) {
            return $date;
        }

        return substr(
            (string) $event->created_at,
            0,
            10
        );
    }

    private function grossProfitDateInRange(
        string $date,
        string $from,
        string $to
    ): bool {
        return preg_match(
            '/^\d{4}-\d{2}-\d{2}$/',
            $date
        ) === 1
            && $date >= $from
            && $date <= $to;
    }

    private function grossProfitDestination(
        object $booking
    ): string {
        $value =
            trim(
                (string) (
                    $booking
                        ->destination_airport
                    ?? $booking
                        ->destination
                    ?? ''
                )
            );

        if (
            preg_match_all(
                '/\b([A-Z]{3})\b/i',
                $value,
                $matches
            ) > 0
            && ! empty(
                $matches[1]
            )
        ) {
            $codes =
                $matches[1];

            return strtoupper(
                (string) end(
                    $codes
                )
            );
        }

        return $value;
    }

    private function grossProfitPax(
        object $booking,
        int $passengerCount
    ): int {
        $stored =
            (int) (
                $booking->pax
                ?? 0
            );

        return $stored > 0
            ? $stored
            : max(
                0,
                $passengerCount
            );
    }

    private function validatedSelection(Request $request): array
    {
        return $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'agent_key' => ['required', 'string', 'max:100'],
        ]);
    }

    private function agentOptions(?string $month = null): array
    {
        $users = DB::table('users')
            ->whereRaw('LOWER(TRIM(role)) = ?', ['agent'])
            ->get(['id', 'name', 'role', 'status'])
            ->keyBy(fn (object $user): string => $this->agentKey($user->name));

        $bookingQuery = DB::table('bookings')
            ->whereNull('deleted_at')
            ->whereNotNull('agent_name')
            ->whereIn(
                DB::raw('LOWER(TRIM(agent_name))'),
                array_keys(self::REPORT_AGENTS)
            );

        if ($month !== null && $month !== '') {
            [$from, $to] = $this->monthBounds($month);

            $bookingQuery
                ->whereDate('booking_date', '>=', $from->toDateString())
                ->whereDate('booking_date', '<=', $to->toDateString());
        }

        $counts = $bookingQuery
            ->select('agent_name', DB::raw('COUNT(*) as booking_count'))
            ->groupBy('agent_name')
            ->get()
            ->groupBy(fn (object $row): string => $this->agentKey($row->agent_name))
            ->map(fn ($rows): int => (int) $rows->sum('booking_count'));

        return collect(self::REPORT_AGENTS)
            ->map(function (string $name, string $key) use ($counts, $users): array {
                $user = $users->get($key);

                return [
                    'key' => $key,
                    'name' => $name,
                    'user_id' => $user ? (int) $user->id : null,
                    'user_role' => $user?->role,
                    'user_status' => $user?->status,
                    'booking_count' => (int) ($counts->get($key) ?? 0),
                    'matched_user' => (bool) $user,
                ];
            })
            ->values()
            ->all();
    }

    private function resolveAgent(string $agentKey): array
    {
        $agent = collect($this->agentOptions())
            ->firstWhere('key', $agentKey);

        abort_if(! $agent, 422, 'Select a valid booking agent.');

        return $agent;
    }

    private function calculateSnapshot(string $month, array $agent): array
    {
        [$from, $to] = $this->monthBounds($month);

        $bookings = DB::table('bookings')
            ->whereNull('deleted_at')
            ->whereRaw(
                'LOWER(TRIM(agent_name)) = ?',
                [strtolower($agent['name'])]
            )
            ->whereDate('booking_date', '>=', $from->toDateString())
            ->whereDate('booking_date', '<=', $to->toDateString())
            ->orderBy('booking_date')
            ->orderBy('id')
            ->get([
                'id',
                'booking_no',
                'booking_date',
                'agent_name',
                'services',
                'status',
                'sale_price',
                'total_amount',
                'passenger_total',
                'paid_amount',
                'ticket_cost',
                'supplier_payable',
                'visa_supplier_payable',
                'visa_basic_cost',
                'visa_tax_cost',
                'visa_apc_cost',
                'visa_safi_cost',
                'basic_cost',
                'tax_cost',
                'apc_cost',
                'safi_cost',
                'additional_expenses',
                'bank_fee',
                'card_fee',
                'apc_payable',
                'misc_fee',
                'updated_at',
            ]);

        // FINANCE_PROFIT_MONTH_OVERRIDE_REPORTING_STAGE2_20260914
        if (
            \Illuminate\Support\Facades\Schema::hasTable(
                'finance_booking_profit_month_overrides'
            )
        ) {
            $profitOverrides =
                DB::table(
                    'finance_booking_profit_month_overrides'
                )
                    ->where(
                        'is_active',
                        true
                    )
                    ->get([
                        'booking_id',
                        'reporting_month',
                    ]);

            if ($profitOverrides->isNotEmpty()) {
                $awayBookingIds =
                    $profitOverrides
                        ->filter(
                            fn (object $row): bool =>
                                substr(
                                    (string) $row->reporting_month,
                                    0,
                                    7
                                ) !== $month
                        )
                        ->pluck('booking_id')
                        ->map(
                            fn ($id): int =>
                                (int) $id
                        )
                        ->values()
                        ->all();

                if ($awayBookingIds !== []) {
                    $bookings =
                        $bookings
                            ->reject(
                                fn (object $booking): bool =>
                                    in_array(
                                        (int) $booking->id,
                                        $awayBookingIds,
                                        true
                                    )
                            )
                            ->values();
                }

                $targetBookingIds =
                    $profitOverrides
                        ->filter(
                            fn (object $row): bool =>
                                substr(
                                    (string) $row->reporting_month,
                                    0,
                                    7
                                ) === $month
                        )
                        ->pluck('booking_id')
                        ->map(
                            fn ($id): int =>
                                (int) $id
                        )
                        ->values()
                        ->all();

                if ($targetBookingIds !== []) {
                    $extraBookings =
                        DB::table('bookings')
                            ->whereNull('deleted_at')
                            ->whereRaw(
                                'LOWER(TRIM(agent_name)) = ?',
                                [
                                    strtolower(
                                        trim(
                                            (string) $agent['name']
                                        )
                                    ),
                                ]
                            )
                            ->whereIn(
                                'id',
                                $targetBookingIds
                            )
                            ->get();

                    $bookings =
                        $bookings
                            ->concat(
                                $extraBookings
                            )
                            ->unique(
                                fn (object $booking): int =>
                                    (int) $booking->id
                            )
                            ->sortBy(
                                fn (object $booking): string =>
                                    sprintf(
                                        '%s-%012d',
                                        (string) (
                                            $booking->booking_date
                                            ?? ''
                                        ),
                                        (int) $booking->id
                                    )
                            )
                            ->values();
                }
            }
        }

        $lines = $bookings
            ->map(fn (object $booking): array => $this->bookingLine($booking))
            ->all();

        $summary = [
            'booking_count' => count($lines),
            'included_count' => 0,
            'excluded_count' => 0,
            'incomplete_count' => 0,
            'sales_total' => 0.0,
            'paid_total' => 0.0,
            'balance_total' => 0.0,
            'cost_total' => 0.0,
            'additional_cost_total' => 0.0,
            'gross_profit_total' => 0.0,
        ];

        foreach ($lines as $line) {
            if (! $line['included']) {
                $summary['excluded_count']++;
                continue;
            }

            $summary['included_count']++;
            $summary['sales_total'] += (float) $line['sale_amount'];
            $summary['paid_total'] += (float) $line['paid_amount'];
            $summary['balance_total'] += (float) $line['balance_amount'];

            if (! $line['cost_complete']) {
                $summary['incomplete_count']++;
                continue;
            }

            $summary['cost_total'] += (float) $line['cost_of_sale'];
            $summary['additional_cost_total'] += (float) $line['additional_costs'];
            $summary['gross_profit_total'] += (float) $line['gross_profit'];
        }

        foreach ([
            'sales_total',
            'paid_total',
            'balance_total',
            'cost_total',
            'additional_cost_total',
            'gross_profit_total',
        ] as $key) {
            $summary[$key] = round($summary[$key], 2);
        }

        $summary['approval_ready'] =
            $summary['included_count'] > 0
            && $summary['incomplete_count'] === 0;

        return [
            'month' => $month,
            'agent_key' => $agent['key'],
            'agent_name' => $agent['name'],
            'agent_user_id' => $agent['user_id'],
            'summary' => $summary,
            'lines' => $lines,
            'source_checksum' => $this->snapshotChecksum($lines),
        ];
    }

    private function bookingLine(object $booking): array
    {
        $sale = (float) $booking->total_amount;
        if ($sale <= 0) {
            $sale = (float) $booking->sale_price;
        }
        if ($sale <= 0) {
            $sale = (float) $booking->passenger_total;
        }

        $paid = (float) $booking->paid_amount;

        // VISA_AGENT_PROFIT_COST_V1_20261006
        $ticketCost =
            (float) (
                $booking->ticket_cost
                ?? 0
            );

        $components =
            array_sum(
                array_map(
                    static fn (string $field): float =>
                        (float) (
                            $booking->{$field}
                            ?? 0
                        ),
                    [
                        'basic_cost',
                        'tax_cost',
                        'apc_cost',
                        'safi_cost',
                    ]
                )
            );

        $supplierPayable =
            (float) (
                $booking->supplier_payable
                ?? 0
            );

        if ($ticketCost > 0) {
            $flightCost = $ticketCost;
            $flightCostSource = 'ticket_cost';
        } elseif ($components > 0) {
            $flightCost = $components;
            $flightCostSource = 'basic_tax_apc_safi';
        } elseif ($supplierPayable > 0) {
            $flightCost = $supplierPayable;
            $flightCostSource = 'supplier_payable';
        } else {
            $flightCost = 0.0;
            $flightCostSource = null;
        }

        $visaSupplierPayable =
            (float) (
                $booking->visa_supplier_payable
                ?? 0
            );

        $visaComponents =
            array_sum(
                array_map(
                    static fn (string $field): float =>
                        (float) (
                            $booking->{$field}
                            ?? 0
                        ),
                    [
                        'visa_basic_cost',
                        'visa_tax_cost',
                        'visa_apc_cost',
                        'visa_safi_cost',
                    ]
                )
            );

        if ($visaSupplierPayable > 0) {
            $visaCost = $visaSupplierPayable;
            $visaCostSource =
                'visa_supplier_payable';
        } elseif ($visaComponents > 0) {
            $visaCost = $visaComponents;
            $visaCostSource =
                'visa_basic_tax_apc_safi';
        } else {
            $visaCost = 0.0;
            $visaCostSource = null;
        }

        $cost =
            $flightCost
            + $visaCost;

        $costSources =
            array_values(
                array_filter([
                    $flightCostSource,
                    $visaCostSource,
                ])
            );

        $costSource =
            $costSources === []
                ? null
                : implode(
                    ' + ',
                    $costSources
                );

        $additionalCosts = array_sum(array_map(
            static fn (string $field): float => (float) $booking->{$field},
            [
                'additional_expenses',
                'bank_fee',
                'card_fee',
                'apc_payable',
                'misc_fee',
            ]
        ));

        $status = strtolower(trim((string) $booking->status));
        $cancelled = in_array($status, self::CANCELLED_STATUSES, true);
        $included = ! $cancelled && $sale > 0;
        $exclusionReason = $cancelled
            ? 'Cancelled, voided, rejected or refunded booking.'
            : ($sale <= 0 ? 'Sale amount is not recorded.' : null);
        $costComplete = $included && $cost > 0;
        $costIssue = $included && ! $costComplete
            ? 'Cost of sale is missing. Update the booking and regenerate.'
            : null;
        $profit = $costComplete
            ? round($sale - $cost - $additionalCosts, 2)
            : null;

        return [
            'booking_id' => (int) $booking->id,
            'booking_updated_at' => $booking->updated_at,
            'booking_no' => (string) $booking->booking_no,
            'booking_date' => (string) $booking->booking_date,
            'agent_name' => trim((string) $booking->agent_name),
            'services' => $booking->services,
            'booking_status' => $booking->status,
            'included' => $included,
            'exclusion_reason' => $exclusionReason,
            'sale_amount' => round($sale, 2),
            'paid_amount' => round($paid, 2),
            'balance_amount' => round(max(0, $sale - $paid), 2),
            'cost_of_sale' => round($cost, 2),
            'additional_costs' => round($additionalCosts, 2),
            'gross_profit' => $profit,
            'cost_source' => $costSource,
            'cost_complete' => $costComplete,
            'cost_issue' => $costIssue,
        ];
    }

    private function snapshotChecksum(array $lines): string
    {
        return hash('sha256', json_encode(array_map(
            static fn (array $line): array => [
                $line['booking_id'],
                $line['booking_updated_at'],
                $line['booking_no'],
                $line['booking_date'],
                $line['agent_name'],
                $line['services'],
                $line['booking_status'],
                $line['exclusion_reason'],
                $line['sale_amount'],
                $line['paid_amount'],
                $line['cost_of_sale'],
                $line['additional_costs'],
                $line['gross_profit'],
                $line['cost_source'],
                $line['included'],
                $line['cost_complete'],
            ],
            $lines
        ), JSON_PRESERVE_ZERO_FRACTION));
    }

    private function summaryColumns(array $summary): array
    {
        return collect($summary)
            ->except('approval_ready')
            ->all();
    }

    private function insertLines(int $sheetId, array $lines, $timestamp): void
    {
        foreach (array_chunk($lines, 250) as $chunk) {
            DB::table('finance_agent_profit_sheet_lines')->insert(
                array_map(
                    static fn (array $line): array => [
                        'sheet_id' => $sheetId,
                        ...$line,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ],
                    $chunk
                )
            );
        }
    }

    private function assertReady(object $sheet): void
    {
        abort_if(
            (int) $sheet->included_count === 0,
            422,
            'The sheet has no eligible bookings.'
        );
        abort_if(
            (int) $sheet->incomplete_count > 0,
            422,
            'Complete every missing booking cost and regenerate before approval.'
        );
    }

    private function assertFresh(object $sheet): void
    {
        $agent = [
            'key' => $sheet->agent_key,
            'name' => $sheet->agent_name,
            'user_id' => $sheet->agent_user_id,
        ];
        $month = Carbon::parse($sheet->report_month)->format('Y-m');
        $current = $this->calculateSnapshot($month, $agent);

        abort_if(
            ! hash_equals($sheet->source_checksum, $current['source_checksum']),
            422,
            'Booking data changed after generation. Regenerate the sheet first.'
        );
    }

    private function sheet(int $sheetId): object
    {
        $this->ensureAvailable();

        $sheet = DB::table('finance_agent_profit_sheets')
            ->where('id', $sheetId)
            ->first();

        abort_if(! $sheet, 404, 'Agent profit sheet not found.');

        return $sheet;
    }

    private function loadSheet(int $sheetId, bool $withLines): array
    {
        $sheet = $this->sheet($sheetId);
        $payload = $this->sheetPayload($sheet);

        if ($withLines) {
            $payload['lines'] = DB::table('finance_agent_profit_sheet_lines')
                ->where('sheet_id', $sheetId)
                ->orderBy('booking_date')
                ->orderBy('id')
                ->get()
                ->map(fn (object $line): array => $this->linePayload($line))
                ->values()
                ->all();

            $payload['events'] = DB::table('finance_agent_profit_sheet_events as events')
                ->leftJoin('users', 'users.id', '=', 'events.user_id')
                ->where('events.sheet_id', $sheetId)
                ->orderByDesc('events.id')
                ->get([
                    'events.id',
                    'events.event_type',
                    'events.from_status',
                    'events.to_status',
                    'events.message',
                    'events.created_at',
                    'users.name as user_name',
                ])
                ->map(static fn (object $event): array => (array) $event)
                ->values()
                ->all();
        }

        return $payload;
    }

    private function sheetPayload(object $sheet): array
    {
        $summary = [
            'booking_count' => (int) $sheet->booking_count,
            'included_count' => (int) $sheet->included_count,
            'excluded_count' => (int) $sheet->excluded_count,
            'incomplete_count' => (int) $sheet->incomplete_count,
            'sales_total' => $this->money($sheet->sales_total),
            'paid_total' => $this->money($sheet->paid_total),
            'balance_total' => $this->money($sheet->balance_total),
            'cost_total' => $this->money($sheet->cost_total),
            'additional_cost_total' => $this->money($sheet->additional_cost_total),
            'gross_profit_total' => $this->money($sheet->gross_profit_total),
        ];
        $summary['approval_ready'] =
            $summary['included_count'] > 0
            && $summary['incomplete_count'] === 0;

        return [
            'id' => (int) $sheet->id,
            'sheet_no' => $sheet->sheet_no,
            'month' => Carbon::parse($sheet->report_month)->format('Y-m'),
            'month_label' => Carbon::parse($sheet->report_month)->format('F Y'),
            'agent_key' => $sheet->agent_key,
            'agent_user_id' => $sheet->agent_user_id
                ? (int) $sheet->agent_user_id
                : null,
            'agent_name' => $sheet->agent_name,
            'status' => $sheet->status,
            'currency' => $sheet->currency,
            'notes' => $sheet->notes,
            'rejection_reason' => $sheet->rejection_reason,
            'summary' => $summary,
            'created_at' => $sheet->created_at,
            'submitted_at' => $sheet->submitted_at,
            'approved_at' => $sheet->approved_at,
            'rejected_at' => $sheet->rejected_at,
        ];
    }

    private function linePayload(object $line): array
    {
        return [
            'id' => (int) $line->id,
            'booking_id' => (int) $line->booking_id,
            'booking_no' => $line->booking_no,
            'booking_date' => $line->booking_date,
            'agent_name' => $line->agent_name,
            'services' => $line->services,
            'booking_status' => $line->booking_status,
            'included' => (bool) $line->included,
            'exclusion_reason' => $line->exclusion_reason,
            'sale_amount' => $this->money($line->sale_amount),
            'paid_amount' => $this->money($line->paid_amount),
            'balance_amount' => $this->money($line->balance_amount),
            'cost_of_sale' => $this->money($line->cost_of_sale),
            'additional_costs' => $this->money($line->additional_costs),
            'gross_profit' => $line->gross_profit === null
                ? null
                : $this->money($line->gross_profit),
            'cost_source' => $line->cost_source,
            'cost_complete' => (bool) $line->cost_complete,
            'cost_issue' => $line->cost_issue,
        ];
    }

    private function recordEvent(
        int $sheetId,
        string $eventType,
        ?string $fromStatus,
        ?string $toStatus,
        Request $request,
        ?string $message = null,
        ?array $metadata = null
    ): void {
        DB::table('finance_agent_profit_sheet_events')->insert([
            'sheet_id' => $sheetId,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'message' => $message,
            'metadata' => $metadata ? json_encode($metadata) : null,
            'user_id' => $request->user()?->id,
            'created_at' => now(),
        ]);
    }

    private function permissions(Request $request): array
    {
        $role = RbacService::normalizeRole($request->user()?->role);

        return [
            'can_view' => in_array($role, self::FINANCE_ROLES, true),
            'can_generate' => in_array($role, self::FINANCE_ROLES, true),
            'can_submit' => in_array($role, self::FINANCE_ROLES, true),
            'can_approve' => in_array($role, self::APPROVER_ROLES, true),
        ];
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(
            $request->user()
            && in_array(
                RbacService::normalizeRole($request->user()->role),
                self::FINANCE_ROLES,
                true
            ),
            403,
            'Finance access is required.'
        );
    }

    private function authorizeApprover(Request $request): void
    {
        abort_unless(
            $request->user()
            && in_array(
                RbacService::normalizeRole($request->user()->role),
                self::APPROVER_ROLES,
                true
            ),
            403,
            'Admin approval access is required.'
        );
    }

    private function ensureAvailable(): void
    {
        foreach ([
            'finance_agent_profit_sheets',
            'finance_agent_profit_sheet_lines',
            'finance_agent_profit_sheet_events',
        ] as $table) {
            abort_unless(
                Schema::hasTable($table),
                503,
                'Agent profit sheet storage is unavailable.'
            );
        }
    }

    private function monthBounds(string $month): array
    {
        $from = Carbon::createFromFormat('Y-m-d', $month . '-01')
            ->startOfMonth();

        return [$from, $from->copy()->endOfMonth()];
    }

    private function agentKey(?string $name): string
    {
        $key = Str::slug(Str::lower(trim((string) $name)), '-');

        return $key !== ''
            ? $key
            : 'agent-' . substr(hash('sha256', (string) $name), 0, 16);
    }

    private function nextSheetNumber(string $month): string
    {
        do {
            $number = 'APS-'
                . str_replace('-', '', $month)
                . '-'
                . Str::upper(Str::random(6));
        } while (
            DB::table('finance_agent_profit_sheets')
                ->where('sheet_no', $number)
                ->exists()
        );

        return $number;
    }

    private function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function csvCell($value): string
    {
        $text = (string) ($value ?? '');

        return preg_match('/^[=+\-@]/', $text)
            ? "'" . $text
            : $text;
    }

    private function downloadName(array $sheet, string $extension): string
    {
        return Str::slug(
            $sheet['sheet_no']
            . '-'
            . $sheet['agent_name']
            . '-'
            . $sheet['month']
        ) . '.' . $extension;
    }
}
