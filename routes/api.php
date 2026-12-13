<?php

use App\Http\Controllers\AdvancedFinanceController;
use App\Http\Controllers\MonthlySalesAuditController;
use App\Http\Controllers\BookingFileController;
use App\Http\Controllers\LegacyDuplicateReceiptController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'password.changed', 'throttle:crm-api', 'portfolio.demo'])->group(function (): void {
    Route::get('bookings/{bookingId}/files', [BookingFileController::class, 'index']);

    // LEGACY_DUPLICATE_RECEIPTS_DISPLAY_V1_20260918
    Route::get(
        'bookings/{bookingId}/legacy-receipts',
        [LegacyDuplicateReceiptController::class, 'index']
    );
    Route::post('bookings/{bookingId}/files', [BookingFileController::class, 'store']);
    Route::get('booking-files/{fileId}/preview', [BookingFileController::class, 'preview'])->name('booking-files.preview');
    Route::get('booking-files/{fileId}/download', [BookingFileController::class, 'download'])->name('booking-files.download');
    Route::delete('booking-files/{fileId}', [BookingFileController::class, 'destroy']);

    Route::prefix('finance/advanced')->group(function (): void {
        Route::get('overview', [AdvancedFinanceController::class, 'overview']);
        Route::get('suppliers', [AdvancedFinanceController::class, 'suppliers']);
        Route::get('ledger', [AdvancedFinanceController::class, 'ledger']);
        Route::get('export', [AdvancedFinanceController::class, 'export']);
        Route::get(
            'sales-audit',
            [MonthlySalesAuditController::class, 'download']
        );
        Route::post('suppliers', [AdvancedFinanceController::class, 'storeSupplier']);
        Route::post('supplier-transactions', [AdvancedFinanceController::class, 'storeSupplierTransaction']);
        Route::post('expenses', [AdvancedFinanceController::class, 'storeExpense']);
        Route::patch('entries/{kind}/{id}/approve', [AdvancedFinanceController::class, 'approve']);
        Route::patch('entries/{kind}/{id}/void', [AdvancedFinanceController::class, 'void']);
    });
});

/*
|--------------------------------------------------------------------------
| Finance Booking Transactions V2
|--------------------------------------------------------------------------
|
| FINANCE_BOOKING_TRANSACTIONS_API_V2
|
*/
Route::middleware([
    'web',
    'auth',
    'password.changed',
    'throttle:crm-api',
    'portfolio.demo',
])
    ->prefix('finance/booking-transactions')
    ->group(function (): void {
        Route::get(
            '/',
            [
                \App\Http\Controllers\FinanceBookingTransactionController::class,
                'index',
            ]
        );

        Route::get(
            'bookings',
            [
                \App\Http\Controllers\FinanceBookingTransactionController::class,
                'bookings',
            ]
        );

        Route::post(
            '/',
            [
                \App\Http\Controllers\FinanceBookingTransactionController::class,
                'store',
            ]
        );

        Route::patch(
            '{id}/approve',
            [
                \App\Http\Controllers\FinanceBookingTransactionController::class,
                'approve',
            ]
        );

        Route::patch(
            '{id}/void',
            [
                \App\Http\Controllers\FinanceBookingTransactionController::class,
                'void',
            ]
        );
    });

// FINANCE_BANK_STATEMENTS_API_V1
Route::middleware([
    'web',
    'auth',
    'password.changed',
    'throttle:crm-api',
    'portfolio.demo',
])->prefix(
    'finance/bank-statements'
)->group(function (): void {
    Route::get(
        '/',
        [
            \App\Http\Controllers\FinanceBankStatementController::class,
            'index',
        ]
    );

    Route::post(
        'upload',
        [
            \App\Http\Controllers\FinanceBankStatementController::class,
            'upload',
        ]
    );

    Route::patch(
        'transactions/{transactionId}/match',
        [
            \App\Http\Controllers\FinanceBankStatementController::class,
            'match',
        ]
    );

    Route::patch(
        'transactions/{transactionId}/unmatch',
        [
            \App\Http\Controllers\FinanceBankStatementController::class,
            'unmatch',
        ]
    );

    Route::patch(
        'transactions/{transactionId}/ignore',
        [
            \App\Http\Controllers\FinanceBankStatementController::class,
            'ignore',
        ]
    );

    Route::patch(
        'transactions/{transactionId}/restore',
        [
            \App\Http\Controllers\FinanceBankStatementController::class,
            'restore',
        ]
    );
});

// FINANCE_DOUBLE_ENTRY_JOURNAL_API_V1
Route::middleware([
    'web',
    'auth',
    'password.changed',
    'throttle:crm-api',
    'portfolio.demo',
])->prefix(
    'finance/journal'
)->group(function (): void {
    // FINANCE_BANK_BOOK_V1B
    Route::get(
        'bank-book',
        [
            \App\Http\Controllers\FinanceBankBookController::class,
            'index',
        ]
    );

    Route::get(
        'heads',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'heads',
        ]
    );

    Route::post(
        'heads',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'storeHead',
        ]
    );

    Route::patch(
        'heads/{headId}',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'updateHead',
        ]
    );

    Route::get(
        'entries',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'entries',
        ]
    );

// FINANCE_JOURNAL_BOOKING_HISTORY_V6_20260813
    Route::get(
        'bookings/{bookingId}/entries',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'bookingEntries',
        ]
    );

    Route::post(
        'entries',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'storeEntry',
        ]
    );

    // FINANCE_JOURNAL_APPROVED_EDIT_CREATED_DATE_V4
    Route::patch(
        'entries/{entryId}',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'updateEntry',
        ]
    );

    Route::patch(
        'entries/{entryId}/approve',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'approve',
        ]
    );

    // FINANCE_JOURNAL_DELETE_V3
    Route::delete(
        'entries/{entryId}',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'deleteEntry',
        ]
    );

    Route::patch(
        'entries/{entryId}/void',
        [
            \App\Http\Controllers\FinanceJournalController::class,
            'void',
        ]
    );
    // FINANCE_BANK_CHARGE_ACTUAL_ONLY_V1B_20260817
    Route::get(
        'bank-charge-rules',
        [
            \App\Http\Controllers\FinanceBankChargeRuleController::class,
            'index',
        ]
    );

    Route::get(
        'bank-charge-statement-transactions',
        [
            \App\Http\Controllers\FinanceBankChargeRuleController::class,
            'statementTransactions',
        ]
    );

    Route::post(
        'bank-charge-rules/calculate',
        [
            \App\Http\Controllers\FinanceBankChargeRuleController::class,
            'calculate',
        ]
    );

    Route::post(
        'bank-charge-rules',
        [
            \App\Http\Controllers\FinanceBankChargeRuleController::class,
            'store',
        ]
    );

    Route::patch(
        'bank-charge-rules/{ruleId}',
        [
            \App\Http\Controllers\FinanceBankChargeRuleController::class,
            'update',
        ]
    );

    // FINANCE_BANK_CHARGE_CATALOG_V2_20260818
    Route::get(
        'bank-charge-catalog-v2',
        [
            \App\Http\Controllers\FinanceBankChargeCatalogController::class,
            'index',
        ]
    );

    Route::post(
        'bank-charge-catalog-v2/calculate',
        [
            \App\Http\Controllers\FinanceBankChargeCatalogController::class,
            'calculate',
        ]
    );

});

// BOOKING_WORKFLOW_API_PRODUCTION_V2_20260817
Route::middleware([
    'web',
    'auth',
    'password.changed',
    'throttle:crm-api',
])->prefix(
    'bookings/{bookingId}/workflow'
)->group(function (): void {
    Route::get(
        'events',
        [
            \App\Http\Controllers\BookingWorkflowController::class,
            'events',
        ]
    );

    Route::post(
        'issue',
        [
            \App\Http\Controllers\BookingWorkflowController::class,
            'issue',
        ]
    );

    Route::post(
        'cancel',
        [
            \App\Http\Controllers\BookingWorkflowController::class,
            'cancel',
        ]
    );

    // BOOKING_REOPEN_ISSUED_ROUTE_V1_20260911
    Route::post(
        'reopen-issued',
        [
            \App\Http\Controllers\BookingWorkflowController::class,
            'reopenIssued',
        ]
    );

    // PAYMENT_LINKED_REFUND_V2: Original payments and refund status.
    Route::get('refund-payments', [
        \App\Http\Controllers\BookingWorkflowController::class,
        'refundPayments',
    ]);

    // BOOKING_REFUND_WORKFLOW_ROUTE_V2_20260911
    Route::post(
        'refund',
        [
            \App\Http\Controllers\BookingWorkflowController::class,
            'refund',
        ]
    );

});


// BOOKING_SUPPLIER_PAYMENTS_V1
Route::middleware([
    'web',
    'auth',
    'password.changed',
    'throttle:crm-api',
    'portfolio.demo',
])->prefix('bookings/{bookingId}/supplier-payments')
  ->group(function (): void {
    Route::get('/', [
        \App\Http\Controllers\BookingSupplierPaymentController::class,
        'index',
    ]);
    Route::post('payable', [
        \App\Http\Controllers\BookingSupplierPaymentController::class,
        'storePayable',
    ]);

    Route::post('{transactionId}/void', [
        \App\Http\Controllers\BookingSupplierPaymentController::class,
        'voidPayment',
    ])->whereNumber('transactionId');

    Route::post('{transactionId}/approve', [
        \App\Http\Controllers\BookingSupplierPaymentController::class,
        'approve',
    ])->whereNumber('transactionId');

    Route::post('/', [
        \App\Http\Controllers\BookingSupplierPaymentController::class,
        'store',
    ]);
});

// FINANCE_AGENT_PROFIT_SHEETS_ROUTES_V1_20260818
Route::middleware([
    'web',
    'auth',
    'password.changed',
    'throttle:crm-api',
])->prefix('finance/agent-profit-sheets')->group(function (): void {
    // FINANCE_PROFIT_MONTH_OVERRIDE_STAGE1_20260914
    Route::get('profit-month-override', [
        \App\Http\Controllers\FinanceBookingProfitMonthOverrideController::class,
        'lookup',
    ]);

    Route::post('profit-month-override', [
        \App\Http\Controllers\FinanceBookingProfitMonthOverrideController::class,
        'store',
    ]);

    Route::get('', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'index',
    ]);
    Route::get('preview', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'preview',
    ]);
    // FINANCE_MONTHLY_GROSS_PROFIT_XLSX_ROUTE_V1_20260911
    Route::get('xlsx', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'xlsx',
    ]);

    Route::post('', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'store',
    ]);
    Route::get('{sheetId}', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'show',
    ])->whereNumber('sheetId');
    Route::post('{sheetId}/submit', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'submit',
    ])->whereNumber('sheetId');
    Route::post('{sheetId}/approve', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'approve',
    ])->whereNumber('sheetId');
    Route::post('{sheetId}/reject', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'reject',
    ])->whereNumber('sheetId');
    Route::get('{sheetId}/pdf', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'pdf',
    ])->whereNumber('sheetId');
    Route::get('{sheetId}/csv', [
        \App\Http\Controllers\FinanceAgentProfitSheetController::class,
        'csv',
    ])->whereNumber('sheetId');
});

/* META_ADS_MARKETING_DASHBOARD_V1_20260828 */
Route::middleware([
    'web',
    'auth',
    'password.changed',
    'throttle:crm-api',
    'portfolio.demo',
])->get('marketing/meta-ads/analytics', function (\Illuminate\Http\Request $request) {
    $user = $request->user();

    abort_unless(
        (
            strtolower(trim((string) $user?->email))
                === 'shehroz@rrtravels.co.uk'
            || (
                (int) ($user?->id ?? 0) === 18
                && strtolower(trim((string) $user?->email))
                    === 'devilalone930@gmail.com'
                && strtolower(trim((string) $user?->role))
                    === 'manager'
            )
        ),
        403
    );

    $days = max(1, min((int) $request->integer('days', 7), 30));

    $latestDate = \Illuminate\Support\Facades\DB::table('meta_ads_daily_metrics')
        ->max('report_date');

    if (! $latestDate) {
        return response()->json([
            'latest_date' => null,
            'days' => $days,
            'markets' => [],
            'combined' => [
                'spend' => 0,
                'leads' => 0,
                'cpl' => null,
                'link_ctr' => 0,
                'link_cpc' => null,
            ],
        ]);
    }

    $end = \Carbon\CarbonImmutable::parse(
        $latestDate,
        'Europe/London'
    )->startOfDay();

    $start = $end->subDays($days - 1);

    $rows = \Illuminate\Support\Facades\DB::table('meta_ads_daily_metrics')
        ->whereBetween('report_date', [
            $start->toDateString(),
            $end->toDateString(),
        ])
        ->whereIn('market', ['gambia', 'lagos'])
        ->orderBy('report_date')
        ->get();

    $baselineStart = $end->subDays(7);
    $baselineEnd = $end->subDay();

    $baselineRows = \Illuminate\Support\Facades\DB::table('meta_ads_daily_metrics')
        ->whereBetween('report_date', [
            $baselineStart->toDateString(),
            $baselineEnd->toDateString(),
        ])
        ->whereIn('market', ['gambia', 'lagos'])
        ->get();

    $makeSummary = function ($marketRows): array {
        $spend = (float) $marketRows->sum('spend');
        $leads = (int) $marketRows->sum('leads');
        $impressions = (int) $marketRows->sum('impressions');
        $linkClicks = (int) $marketRows->sum('link_clicks');

        return [
            'spend' => round($spend, 2),
            'leads' => $leads,
            'cpl' => $leads > 0
                ? round($spend / $leads, 2)
                : null,
            'impressions' => $impressions,
            'reach' => (int) $marketRows->sum('reach'),
            'clicks' => (int) $marketRows->sum('clicks'),
            'link_clicks' => $linkClicks,
            'link_ctr' => $impressions > 0
                ? round(($linkClicks / $impressions) * 100, 2)
                : 0,
            'link_cpc' => $linkClicks > 0
                ? round($spend / $linkClicks, 2)
                : null,
        ];
    };

    $markets = collect([
        'gambia' => 'Gambia',
        'lagos' => 'Lagos',
    ])->map(function ($label, $market) use (
        $rows,
        $baselineRows,
        $makeSummary
    ) {
        $marketRows = $rows
            ->where('market', $market)
            ->values();

        $latest = $marketRows
            ->sortByDesc('report_date')
            ->first();

        $summary = $makeSummary($marketRows);

        $baseline = $makeSummary(
            $baselineRows
                ->where('market', $market)
                ->values()
        );

        $latestCpl = $latest && (int) $latest->leads > 0
            ? (float) $latest->spend / (int) $latest->leads
            : null;

        $state = 'stable';
        $verdict = 'No action needed.';

        if ($latest && (int) $latest->leads === 0) {
            if ((float) $latest->spend >= 5) {
                $state = 'review';
                $verdict = 'Review delivery: meaningful spend with no leads.';
            } else {
                $state = 'watch';
                $verdict = 'Low-volume day. Wait for more data.';
            }
        } elseif (
            $latestCpl !== null
            && $baseline['cpl'] !== null
            && $baseline['cpl'] > 0
        ) {
            $change = (
                ($latestCpl - $baseline['cpl'])
                / $baseline['cpl']
            ) * 100;

            if ($change <= -15) {
                $state = 'improving';
                $verdict =
                    'Improving: latest CPL is '.
                    number_format(abs($change), 1).
                    '% below the 7-day baseline.';
            } elseif ($change >= 20) {
                $state = 'worse';
                $verdict =
                    'Worse: latest CPL is '.
                    number_format($change, 1).
                    '% above the 7-day baseline.';
            }
        }

        return [
            'key' => $market,
            'label' => $label,
            'summary' => $summary,
            'baseline' => $baseline,
            'latest' => $latest ? [
                'date' => $latest->report_date,
                'status' => $latest->effective_status,
                'spend' => (float) $latest->spend,
                'leads' => (int) $latest->leads,
                'cpl' => $latest->cpl === null
                    ? null
                    : (float) $latest->cpl,
                'link_ctr' => (float) $latest->link_ctr,
                'link_cpc' => $latest->link_cpc === null
                    ? null
                    : (float) $latest->link_cpc,
                'link_clicks' => (int) $latest->link_clicks,
            ] : null,
            'analysis' => [
                'state' => $state,
                'verdict' => $verdict,
            ],
            'daily' => $marketRows
                ->map(fn ($row) => [
                    'date' => $row->report_date,
                    'spend' => (float) $row->spend,
                    'leads' => (int) $row->leads,
                    'cpl' => $row->cpl === null
                        ? null
                        : (float) $row->cpl,
                    'link_ctr' => (float) $row->link_ctr,
                    'link_cpc' => $row->link_cpc === null
                        ? null
                        : (float) $row->link_cpc,
                    'link_clicks' => (int) $row->link_clicks,
                ])
                ->values(),
        ];
    })->values();

    $combined = $makeSummary($rows);

    return response()->json([
        'latest_date' => $end->toDateString(),
        'from_date' => $start->toDateString(),
        'days' => $days,
        'timezone' => 'Europe/London',
        'read_only' => true,
        'markets' => $markets,
        'combined' => $combined,
    ]);
});
