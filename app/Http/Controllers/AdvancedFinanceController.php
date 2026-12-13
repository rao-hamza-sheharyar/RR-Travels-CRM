<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Services\FinanceLedgerService;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdvancedFinanceController extends Controller
{
    private const PAYMENT_METHODS = [
        'Bank Transfer',
        'Card',
        'Cash',
        'Stripe',
        'Direct Debit',
        'Cheque',
        'Other',
    ];

    private const EXPENSE_CATEGORIES = [
        'Airline / Ticketing',
        'Bank Charges',
        'Card Charges',
        'Commission',
        'Marketing',
        'Office',
        'Payroll',
        'Professional Fees',
        'Refund',
        'Software',
        'Travel',
        'Utilities',
        'Other',
    ];

    public function __construct(
        private readonly FinanceLedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {
    }

    public function overview(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();
        [$from, $to] = $this->dateRange($request);

        return response()->json([
            'summary' => $this->ledger->summary($from, $to),
            'suppliers' => $this->ledger->supplierBalances(),
            'ledger' => $this->ledger->recentLedger($from, $to),

            // FINANCE_CR_CUSTOMER_RECEIPT_LEDGER_V1B
            'customer_receipts' =>
                $this->ledger->customerReceiptRows(
                    $from,
                    $to
                ),

            'payment_methods' => self::PAYMENT_METHODS,
            'expense_categories' => self::EXPENSE_CATEGORIES,
            'permissions' => [
                'can_create' => $this->canCreate($request),
                'can_approve' => $this->canApprove($request),
                'can_void' => $this->canApprove($request),
            ],
            'refreshed_at' => now(FinanceLedgerService::TIMEZONE)->toIso8601String(),
        ]);
    }

    public function suppliers(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        return response()->json([
            'data' => $this->ledger->supplierBalances(),
            'refreshed_at' => now(FinanceLedgerService::TIMEZONE)->toIso8601String(),
        ]);
    }

    public function ledger(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();
        [$from, $to] = $this->dateRange($request);

        $rows = $this->ledger->recentLedger($from, $to, 1000);
        $kind = strtolower(trim((string) $request->query('kind', 'all')));
        $status = strtolower(trim((string) $request->query('status', 'all')));
        $search = strtolower(trim((string) $request->query('search', '')));

        if (in_array($kind, ['supplier', 'expense'], true)) {
            $rows = $rows->where('kind', $kind)->values();
        }
        if (in_array($status, ['pending', 'approved', 'voided'], true)) {
            $rows = $rows->where('status', $status)->values();
        }
        if ($search !== '') {
            $rows = $rows->filter(function (array $row) use ($search): bool {
                $haystack = strtolower(implode(' ', array_filter([
                    $row['category'] ?? null,
                    $row['party'] ?? null,
                    $row['description'] ?? null,
                    $row['reference'] ?? null,
                    $row['payment_method'] ?? null,
                ])));

                return str_contains($haystack, $search);
            })->values();
        }

        return response()->json([
            'data' => $rows,
            'from' => $from,
            'to' => $to,
            'refreshed_at' => now(FinanceLedgerService::TIMEZONE)->toIso8601String(),
        ]);
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        abort_unless($this->canCreate($request), 403, 'You cannot create finance suppliers.');
        $this->ensureAvailable();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:160', Rule::unique('finance_suppliers', 'name')],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:80'],
            'account_reference' => ['nullable', 'string', 'max:160'],
            'opening_balance' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'currency' => ['nullable', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $id = DB::table('finance_suppliers')->insertGetId([
            'name' => trim($data['name']),
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'account_reference' => $data['account_reference'] ?? null,
            'opening_balance' => (float) ($data['opening_balance'] ?? 0),
            'currency' => strtoupper((string) ($data['currency'] ?? 'GBP')),
            'status' => 'active',
            'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = (array) DB::table('finance_suppliers')->where('id', $id)->first();
        $this->audit->log($request, 'finance_supplier.created', 'finance_suppliers', $id, null, $record);

        return response()->json($record, 201);
    }

    public function storeSupplierTransaction(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        abort_unless($this->canCreate($request), 403, 'You cannot create supplier ledger entries.');
        $this->ensureAvailable();

        $data = $request->validate([
            'supplier_id' => ['nullable', 'integer', 'exists:finance_suppliers,id'],
            'supplier_name' => ['required_without:supplier_id', 'nullable', 'string', 'max:160'],
            'booking_id' => ['nullable', 'integer', 'exists:bookings,id'],
            'entry_type' => ['required', Rule::in(['payment', 'refund'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'transaction_date' => ['required', 'date_format:Y-m-d'],
            'payment_method' => ['required', Rule::in(self::PAYMENT_METHODS)],
            'reference' => ['nullable', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $supplierId = $this->resolveSupplier($request, $data);
        $this->rejectDuplicateReference(
            'finance_supplier_transactions',
            $data['reference'] ?? null,
            (float) $data['amount'],
            $data['transaction_date'],
            ['supplier_id' => $supplierId],
        );

        $approved = $this->canApprove($request);
        $id = DB::transaction(function () use ($request, $data, $supplierId, $approved): int {
            return DB::table('finance_supplier_transactions')->insertGetId([
                'supplier_id' => $supplierId,
                'booking_id' => $data['booking_id'] ?? null,
                'entry_type' => $data['entry_type'],
                'amount' => (float) $data['amount'],
                'transaction_date' => $data['transaction_date'],
                'payment_method' => $data['payment_method'],
                'reference' => filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null,
                'notes' => $data['notes'] ?? null,
                'status' => $approved ? 'approved' : 'pending',
                'created_by' => $request->user()?->id,
                'approved_by' => $approved ? $request->user()?->id : null,
                'approved_at' => $approved ? now() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $record = (array) DB::table('finance_supplier_transactions')->where('id', $id)->first();
        $this->audit->log($request, 'finance_supplier_transaction.created', 'finance_supplier_transactions', $id, null, $record);

        return response()->json($record, 201);
    }

    public function storeExpense(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        abort_unless($this->canCreate($request), 403, 'You cannot create finance expenses.');
        $this->ensureAvailable();

        $data = $request->validate([
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'category' => ['required', Rule::in(self::EXPENSE_CATEGORIES)],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'payment_method' => ['required', Rule::in(self::PAYMENT_METHODS)],
            'reference' => ['nullable', 'string', 'max:160'],
            'booking_id' => ['nullable', 'integer', 'exists:bookings,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:finance_suppliers,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->rejectDuplicateReference(
            'finance_expenses',
            $data['reference'] ?? null,
            (float) $data['amount'],
            $data['expense_date'],
        );

        $approved = $this->canApprove($request);
        $id = DB::table('finance_expenses')->insertGetId([
            'expense_date' => $data['expense_date'],
            'category' => $data['category'],
            'description' => trim($data['description']),
            'amount' => (float) $data['amount'],
            'payment_method' => $data['payment_method'],
            'reference' => filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null,
            'booking_id' => $data['booking_id'] ?? null,
            'supplier_id' => $data['supplier_id'] ?? null,
            'notes' => $data['notes'] ?? null,
            'status' => $approved ? 'approved' : 'pending',
            'created_by' => $request->user()?->id,
            'approved_by' => $approved ? $request->user()?->id : null,
            'approved_at' => $approved ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = (array) DB::table('finance_expenses')->where('id', $id)->first();
        $this->audit->log($request, 'finance_expense.created', 'finance_expenses', $id, null, $record);

        return response()->json($record, 201);
    }

    public function approve(Request $request, string $kind, int $id): JsonResponse
    {
        $this->authorizeFinance($request);
        abort_unless($this->canApprove($request), 403, 'Only Admin or Super Admin can approve finance entries.');
        $this->ensureAvailable();

        [$table, $record] = $this->entry($kind, $id);
        abort_if($record->status === 'voided', 422, 'A voided finance entry cannot be approved.');

        $before = (array) $record;
        DB::table($table)->where('id', $id)->update([
            'status' => 'approved',
            'approved_by' => $request->user()?->id,
            'approved_at' => now(),
            'updated_at' => now(),
        ]);
        $after = (array) DB::table($table)->where('id', $id)->first();
        $this->audit->log($request, 'finance_entry.approved', $table, $id, $before, $after);

        return response()->json($after);
    }

    public function void(Request $request, string $kind, int $id): JsonResponse
    {
        $this->authorizeFinance($request);
        abort_unless($this->canApprove($request), 403, 'Only Admin or Super Admin can void finance entries.');
        $this->ensureAvailable();

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        [$table, $record] = $this->entry($kind, $id);
        abort_if($record->status === 'voided', 422, 'Finance entry is already voided.');

        $before = (array) $record;
        DB::table($table)->where('id', $id)->update([
            'status' => 'voided',
            'voided_by' => $request->user()?->id,
            'voided_at' => now(),
            'void_reason' => trim($data['reason']),
            'updated_at' => now(),
        ]);
        $after = (array) DB::table($table)->where('id', $id)->first();
        $this->audit->log($request, 'finance_entry.voided', $table, $id, $before, $after);

        return response()->json($after);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();
        [$from, $to] = $this->dateRange($request);
        $dataset = strtolower(trim((string) $request->query('dataset', 'ledger')));
        abort_unless(in_array($dataset, ['ledger', 'suppliers', 'receipts', 'summary'], true), 422, 'Unsupported finance export.');

        [$headers, $rows] = match ($dataset) {
            'suppliers' => [
                ['Supplier', 'Bookings', 'Ticket Cost', 'Supplier Payable', 'Opening Balance', 'Approved Payments', 'Refunds', 'Outstanding', 'Credit Balance'],
                $this->ledger->supplierBalances()->map(fn (array $row): array => [
                    $row['name'],
                    $row['bookings_count'],
                    $row['recorded_ticket_cost'],
                    $row['recorded_supplier_payable'],
                    $row['opening_balance'],
                    $row['approved_payments'],
                    $row['approved_refunds'],
                    $row['outstanding'],
                    $row['credit_balance'],
                ]),
            ],
            'receipts' => [
                ['Payment ID', 'Booking ID', 'Booking No', 'Customer', 'Payment Date', 'Method', 'Amount', 'Reference'],
                $this->ledger->customerReceiptRows($from, $to)->map(fn (object $row): array => [
                    $row->id ?? null,
                    $row->booking_id ?? null,
                    $row->booking_no ?? null,
                    $row->customer_name ?? null,
                    $row->payment_date ?? null,
                    $row->method ?? null,
                    $row->amount ?? null,
                    $row->payment_reference ?? $row->reference ?? null,
                ]),
            ],
            'summary' => [
                ['Metric', 'Value', 'From', 'To', 'Currency'],
                collect($this->ledger->summary($from, $to))
                    ->only([
                        'customer_receipts', 'sales_booked', 'cost_of_sales', 'gross_profit', 'approved_expenses',
                        'net_profit', 'supplier_payments', 'supplier_outstanding', 'supplier_credit_balance',
                        'pending_supplier_payments', 'pending_expenses', 'bookings_count', 'unreconciled_bookings_count',
                    ])
                    ->map(fn ($value, string $metric): array => [$metric, $value, $from, $to, 'GBP'])
                    ->values(),
            ],
            default => [
                ['Type', 'ID', 'Date', 'Category', 'Party', 'Description', 'Amount', 'Method', 'Reference', 'Booking ID', 'Status', 'Created By', 'Approved By'],
                $this->ledger->recentLedger($from, $to, 5000)->map(fn (array $row): array => [
                    $row['kind'],
                    $row['id'],
                    $row['date'],
                    $row['category'],
                    $row['party'],
                    $row['description'],
                    $row['amount'],
                    $row['payment_method'],
                    $row['reference'],
                    $row['booking_id'],
                    $row['status'],
                    $row['created_by_name'],
                    $row['approved_by_name'],
                ]),
            ],
        };

        $filename = sprintf('rr-travels-finance-%s-%s-to-%s.csv', $dataset, $from, $to);

        return response()->streamDownload(function () use ($headers, $rows): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $headers);
            foreach ($rows as $row) {
                fputcsv($output, array_map(fn ($value) => $this->safeCsvValue($value), $row));
            }
            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    private function resolveSupplier(Request $request, array $data): int
    {
        if (! empty($data['supplier_id'])) {
            return (int) $data['supplier_id'];
        }

        $name = trim((string) ($data['supplier_name'] ?? ''));
        $existing = DB::table('finance_suppliers')->whereRaw('LOWER(name) = ?', [strtolower($name)])->first();
        if ($existing) {
            return (int) $existing->id;
        }

        return (int) DB::table('finance_suppliers')->insertGetId([
            'name' => $name,
            'opening_balance' => 0,
            'currency' => 'GBP',
            'status' => 'active',
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function rejectDuplicateReference(string $table, ?string $reference, float $amount, string $date, array $extra = []): void
    {
        if (blank($reference)) {
            return;
        }

        $dateColumn = $table === 'finance_expenses' ? 'expense_date' : 'transaction_date';
        $query = DB::table($table)
            ->whereRaw('LOWER(reference) = ?', [strtolower(trim((string) $reference))])
            ->where($dateColumn, $date)
            ->where('amount', $amount)
            ->where('status', '!=', 'voided');

        foreach ($extra as $column => $value) {
            $query->where($column, $value);
        }

        abort_if($query->exists(), 422, 'A matching finance entry with this reference, amount and date already exists.');
    }

    private function entry(string $kind, int $id): array
    {
        $table = match ($kind) {
            'supplier' => 'finance_supplier_transactions',
            'expense' => 'finance_expenses',
            default => abort(404, 'Finance entry type not found.'),
        };
        $record = DB::table($table)->where('id', $id)->first();
        abort_if(! $record, 404, 'Finance entry not found.');

        return [$table, $record];
    }

    private function dateRange(Request $request): array
    {
        $today = now(FinanceLedgerService::TIMEZONE)->toDateString();
        $defaultFrom = now(FinanceLedgerService::TIMEZONE)->startOfMonth()->toDateString();
        $data = validator([
            'from' => $request->query('from', $defaultFrom),
            'to' => $request->query('to', $today),
        ], [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();

        return [$data['from'], $data['to']];
    }

    private function ensureAvailable(): void
    {
        abort_unless($this->ledger->available(), 503, 'Finance ledger migration has not been applied yet.');
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array(RbacService::normalizeRole($request->user()?->role), ['Super Admin', 'Admin', 'Finance', 'Finance Team'], true), 403);
    }

    private function canCreate(Request $request): bool
    {
        return in_array(RbacService::normalizeRole($request->user()?->role), ['Super Admin', 'Admin', 'Finance', 'Finance Team'], true);
    }

    private function canApprove(Request $request): bool
    {
        return in_array(RbacService::normalizeRole($request->user()?->role), ['Super Admin', 'Admin'], true);
    }

    private function safeCsvValue(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = ltrim($value);
        return $trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)
            ? "'".$value
            : $value;
    }
}
