<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanceBankChargeRuleController extends Controller
{
    private const FINANCE_ROLES = [
        'Super Admin',
        'Admin',
        'Finance',
        'Finance Team',
    ];

    private const MANAGER_ROLES = [
        'Super Admin',
        'Admin',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $rules = DB::table('finance_bank_charge_rules as rules')
            ->join(
                'finance_transaction_heads as provider',
                'provider.id',
                '=',
                'rules.provider_head_id'
            )
            ->join(
                'finance_transaction_heads as charge',
                'charge.id',
                '=',
                'rules.charge_head_id'
            )
            ->orderByDesc('rules.is_active')
            ->orderBy('provider.name')
            ->orderByDesc('rules.priority')
            ->orderByDesc('rules.id')
            ->get([
                'rules.*',
                'provider.name as provider_name',
                'charge.name as charge_head_name',
            ])
            ->map(fn (object $rule): array => $this->serializeRule($rule))
            ->values();

        $heads = DB::table('finance_transaction_heads')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'account_type', 'normal_balance'])
            ->map(static fn (object $head): array => [
                'id' => (int) $head->id,
                'code' => $head->code,
                'name' => $head->name,
                'account_type' => $head->account_type,
                'normal_balance' => $head->normal_balance,
            ])
            ->values();

        return response()->json([
            'data' => $rules,
            'heads' => $heads,
            'can_manage' => $this->canManage($request),
            'supported_methods' => [
                'actual',
                'percentage',
                'fixed',
                'combined',
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManager($request);
        $this->ensureAvailable();

        $values = $this->validatedRule($request);
        $this->validateHeads($values);
        $this->validateRuleValues($values);

        $rule = DB::transaction(function () use ($request, $values): object {
            $timestamp = now();
            $id = DB::table('finance_bank_charge_rules')->insertGetId([
                ...$values,
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

            $created = DB::table('finance_bank_charge_rules')
                ->where('id', $id)
                ->first();

            $this->audit($request, $id, 'created', null, (array) $created);

            return $created;
        });

        return response()->json([
            'data' => $this->loadRule((int) $rule->id),
            'message' => 'Bank charge rule created successfully.',
        ], 201);
    }

    public function update(
        Request $request,
        int $ruleId
    ): JsonResponse {
        $this->authorizeManager($request);
        $this->ensureAvailable();

        $values = $this->validatedRule($request);
        $this->validateHeads($values);
        $this->validateRuleValues($values);

        DB::transaction(function () use ($request, $ruleId, $values): void {
            $before = DB::table('finance_bank_charge_rules')
                ->where('id', $ruleId)
                ->lockForUpdate()
                ->first();

            abort_if(! $before, 404, 'Bank charge rule not found.');

            DB::table('finance_bank_charge_rules')
                ->where('id', $ruleId)
                ->update([
                    ...$values,
                    'updated_by' => $request->user()?->id,
                    'updated_at' => now(),
                ]);

            $after = DB::table('finance_bank_charge_rules')
                ->where('id', $ruleId)
                ->first();

            $this->audit(
                $request,
                $ruleId,
                'updated',
                (array) $before,
                (array) $after
            );
        });

        return response()->json([
            'data' => $this->loadRule($ruleId),
            'message' => 'Bank charge rule updated successfully.',
        ]);
    }

    public function calculate(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        $data = $request->validate([
            'provider_head_id' => ['required', 'integer', 'min:1'],
            'direction' => ['required', 'in:incoming,outgoing'],
            'gross_amount' => ['required', 'numeric', 'min:0.01', 'max:999999999.99'],
            'currency' => ['nullable', 'string', 'size:3'],
            'payment_method' => ['nullable', 'string', 'max:80'],
            'transaction_date' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'booking_reference' => ['nullable', 'string', 'max:100'],
            'payment_link_request_id' => ['nullable', 'integer', 'min:1'],
            'bank_transaction_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $provider = DB::table('finance_transaction_heads')
            ->where('id', (int) $data['provider_head_id'])
            ->where('is_active', true)
            ->first();

        abort_if(! $provider, 422, 'Active provider transaction head not found.');

        $currency = strtoupper((string) ($data['currency'] ?? 'GBP'));
        $date = Carbon::parse(
            $data['transaction_date'] ?? now()->toDateString()
        )->toDateString();

        $gross = round((float) $data['gross_amount'], 2);
        $actual = null;
        $rule = null;

        if (! empty($data['bank_transaction_id'])) {
            $actual = $this->statementActualFee(
                (int) $data['bank_transaction_id'],
                $currency
            );
            $fee = round((float) $actual->money_out, 2);
        } else {
            $rule = $this->matchingRule(
                (int) $provider->id,
                $data['direction'],
                $currency,
                $data['payment_method'] ?? null,
                $date
            );

            abort_if(
                ! $rule,
                422,
                'No verified actual fee or active documented tariff is available for this provider.'
            );

            if ($rule->calculation_method === 'actual') {
                abort_unless(
                    strcasecmp((string) $provider->name, 'Stripe') === 0,
                    422,
                    'API actual-fee lookup is currently supported only for Stripe.'
                );

                $actual = $this->stripeActualFee($data, $gross, $currency);
                $fee = round((float) $actual->stripe_fee, 2);
            } else {
                $percentageFee = round(
                    $gross * ((float) $rule->percentage_rate / 100),
                    2
                );
                $fixedFee = round((float) $rule->fixed_fee, 2);

                $fee = match ($rule->calculation_method) {
                    'percentage' => $percentageFee,
                    'fixed' => $fixedFee,
                    'combined' => $percentageFee + $fixedFee,
                    default => abort(422, 'Unsupported bank charge calculation method.'),
                };

                if ($rule->minimum_fee !== null) {
                    $fee = max($fee, (float) $rule->minimum_fee);
                }

                if ($rule->maximum_fee !== null) {
                    $fee = min($fee, (float) $rule->maximum_fee);
                }

                $fee = round($fee, 2);
            }
        }

        abort_if($fee < 0, 422, 'Calculated bank charge cannot be negative.');
        abort_if(
            $data['direction'] === 'incoming' && $fee >= $gross,
            422,
            'Incoming bank charge must be lower than the gross amount.'
        );

        $bankMovement = $data['direction'] === 'incoming'
            ? $gross - $fee
            : $gross + $fee;

        $chargeHeadId = $rule
            ? (int) $rule->charge_head_id
            : (int) DB::table('finance_transaction_heads')
                ->where('name', 'Bank Charges')
                ->value('id');

        $chargeHead = DB::table('finance_transaction_heads')
            ->where('id', $chargeHeadId)
            ->where('is_active', true)
            ->first();

        abort_if(! $chargeHead, 422, 'Configured bank charge head is inactive or missing.');

        return response()->json([
            'data' => [
                'rule' => $rule
                    ? $this->serializeRule($rule)
                    : null,
                'provider' => [
                    'id' => (int) $provider->id,
                    'name' => $provider->name,
                ],
                'charge_head' => [
                    'id' => (int) $chargeHead->id,
                    'name' => $chargeHead->name,
                ],
                'direction' => $data['direction'],
                'currency' => $currency,
                'gross_amount' => number_format($gross, 2, '.', ''),
                'bank_charge' => number_format($fee, 2, '.', ''),
                'bank_movement' => number_format($bankMovement, 2, '.', ''),
                'fee_applies' => $fee > 0,
                'actual_source' => $actual
                    ? $this->serializeActualSource($actual)
                    : null,
                'balanced_line_template' => $this->lineTemplate(
                    $data['direction'],
                    (int) $provider->id,
                    (int) $chargeHead->id,
                    $gross,
                    $fee,
                    $bankMovement
                ),
            ],
        ]);
    }

    public function statementTransactions(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);
        $this->ensureAvailable();

        abort_unless(
            Schema::hasTable('finance_bank_transactions')
            && Schema::hasTable('finance_bank_statement_imports'),
            503,
            'Bank statement imports are unavailable.'
        );

        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'currency' => ['nullable', 'string', 'size:3'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = DB::table('finance_bank_transactions as transaction')
            ->join(
                'finance_bank_statement_imports as statement',
                'statement.id',
                '=',
                'transaction.import_id'
            )
            ->where('transaction.status', 'unmatched')
            ->where('transaction.money_out', '>', 0);

        if (filled($data['currency'] ?? null)) {
            $query->where(
                'transaction.currency',
                strtoupper($data['currency'])
            );
        }

        if (filled($data['search'] ?? null)) {
            $search = trim($data['search']);
            $query->where(function ($builder) use ($search): void {
                $builder
                    ->where('transaction.description', 'like', "%{$search}%")
                    ->orWhere('transaction.reference', 'like', "%{$search}%")
                    ->orWhere('statement.bank_name', 'like', "%{$search}%")
                    ->orWhere('statement.account_name', 'like', "%{$search}%");
            });
        }

        $rows = $query
            ->orderByDesc('transaction.transaction_date')
            ->orderByDesc('transaction.id')
            ->limit((int) ($data['limit'] ?? 100))
            ->get([
                'transaction.id',
                'transaction.transaction_date',
                'transaction.description',
                'transaction.reference',
                'transaction.money_out',
                'transaction.currency',
                'transaction.status',
                'statement.bank_name',
                'statement.account_name',
                'statement.account_last4',
            ])
            ->map(function (object $row): array {
                return [
                    ...(array) $row,
                    'id' => (int) $row->id,
                    'money_out' => number_format((float) $row->money_out, 2, '.', ''),
                    'looks_like_charge' => $this->looksLikeStatementCharge($row),
                ];
            })
            ->values();

        return response()->json([
            'data' => $rows,
            'message' => $rows->isEmpty()
                ? 'No unmatched bank-statement debit transactions are available.'
                : null,
        ]);
    }

    private function validatedRule(Request $request): array
    {
        $data = $request->validate([
            'provider_head_id' => ['required', 'integer', 'min:1'],
            'charge_head_id' => ['required', 'integer', 'min:1'],
            'direction' => ['required', 'in:incoming,outgoing,both'],
            'calculation_method' => ['required', 'in:actual,percentage,fixed,combined'],
            'percentage_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'fixed_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'minimum_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'maximum_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'currency' => ['required', 'string', 'size:3'],
            'payment_method' => ['nullable', 'string', 'max:80'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return [
            'provider_head_id' => (int) $data['provider_head_id'],
            'charge_head_id' => (int) $data['charge_head_id'],
            'direction' => $data['direction'],
            'calculation_method' => $data['calculation_method'],
            'percentage_rate' => round((float) ($data['percentage_rate'] ?? 0), 4),
            'fixed_fee' => round((float) ($data['fixed_fee'] ?? 0), 2),
            'minimum_fee' => array_key_exists('minimum_fee', $data)
                && $data['minimum_fee'] !== null
                    ? round((float) $data['minimum_fee'], 2)
                    : null,
            'maximum_fee' => array_key_exists('maximum_fee', $data)
                && $data['maximum_fee'] !== null
                    ? round((float) $data['maximum_fee'], 2)
                    : null,
            'currency' => strtoupper($data['currency']),
            'payment_method' => filled($data['payment_method'] ?? null)
                ? trim($data['payment_method'])
                : null,
            'effective_from' => $data['effective_from'] ?? null,
            'effective_to' => $data['effective_to'] ?? null,
            'priority' => (int) ($data['priority'] ?? 100),
            'is_active' => (bool) $data['is_active'],
            'notes' => filled($data['notes'] ?? null)
                ? trim($data['notes'])
                : null,
        ];
    }

    private function validateHeads(array $values): void
    {
        abort_if(
            $values['provider_head_id'] === $values['charge_head_id'],
            422,
            'Provider and bank charge heads must be different.'
        );

        $heads = DB::table('finance_transaction_heads')
            ->whereIn('id', [
                $values['provider_head_id'],
                $values['charge_head_id'],
            ])
            ->where('is_active', true)
            ->count();

        abort_unless(
            $heads === 2,
            422,
            'Provider and bank charge heads must both be active.'
        );
    }

    private function validateRuleValues(array $values): void
    {
        if ($values['effective_from'] && $values['effective_to']) {
            abort_if(
                $values['effective_from'] > $values['effective_to'],
                422,
                'Effective from date cannot be after effective to date.'
            );
        }

        if ($values['minimum_fee'] !== null && $values['maximum_fee'] !== null) {
            abort_if(
                $values['minimum_fee'] > $values['maximum_fee'],
                422,
                'Minimum fee cannot be greater than maximum fee.'
            );
        }

        if ($values['calculation_method'] === 'actual') {
            $providerName = DB::table('finance_transaction_heads')
                ->where('id', $values['provider_head_id'])
                ->value('name');

            abort_unless(
                strcasecmp((string) $providerName, 'Stripe') === 0,
                422,
                'Actual-fee rules are currently supported only for Stripe.'
            );
        }
    }

    private function matchingRule(
        int $providerHeadId,
        string $direction,
        string $currency,
        ?string $paymentMethod,
        string $date
    ): ?object {
        $query = DB::table('finance_bank_charge_rules')
            ->where('provider_head_id', $providerHeadId)
            ->where('is_active', true)
            ->where('currency', $currency)
            ->whereIn('direction', [$direction, 'both'])
            ->where(function ($builder) use ($date): void {
                $builder
                    ->whereNull('effective_from')
                    ->orWhereDate('effective_from', '<=', $date);
            })
            ->where(function ($builder) use ($date): void {
                $builder
                    ->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $date);
            });

        if (filled($paymentMethod)) {
            $query->where(function ($builder) use ($paymentMethod): void {
                $builder
                    ->whereNull('payment_method')
                    ->orWhere('payment_method', $paymentMethod);
            });
        } else {
            $query->whereNull('payment_method');
        }

        return $query
            ->orderByRaw('CASE WHEN direction = ? THEN 0 ELSE 1 END', [$direction])
            ->when(
                filled($paymentMethod),
                fn ($builder) => $builder->orderByRaw(
                    'CASE WHEN payment_method = ? THEN 0 ELSE 1 END',
                    [$paymentMethod]
                )
            )
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->first();
    }

    private function stripeActualFee(
        array $data,
        float $gross,
        string $currency
    ): object {
        abort_unless(
            Schema::hasTable('payment_link_requests'),
            503,
            'Payment link requests are unavailable for Stripe fee lookup.'
        );

        $query = DB::table('payment_link_requests as request')
            ->leftJoin('bookings', 'bookings.id', '=', 'request.booking_id')
            ->where('request.status', 'paid')
            ->whereNotNull('request.stripe_fee');

        if (! empty($data['payment_link_request_id'])) {
            $query->where('request.id', (int) $data['payment_link_request_id']);
        } elseif (filled($data['reference'] ?? null)) {
            $reference = trim($data['reference']);
            $query->where(function ($builder) use ($reference): void {
                $builder
                    ->where('request.request_no', $reference)
                    ->orWhere('request.stripe_payment_intent_id', $reference)
                    ->orWhere('request.stripe_checkout_session_id', $reference)
                    ->orWhere('request.stripe_charge_id', $reference)
                    ->orWhere('request.balance_transaction_id', $reference);
            });
        } elseif (filled($data['booking_reference'] ?? null)) {
            $query->where(
                'bookings.booking_no',
                trim($data['booking_reference'])
            );
        } else {
            abort(
                422,
                'Stripe actual-fee lookup requires a payment request ID, Stripe/payment reference or booking reference.'
            );
        }

        $candidates = $query
            ->orderByDesc('request.paid_at')
            ->orderByDesc('request.id')
            ->limit(20)
            ->get([
                'request.*',
                'bookings.booking_no',
            ]);

        $matched = $candidates->first(function (object $row) use ($gross, $currency): bool {
            $rowCurrency = strtoupper((string) (
                $row->paid_currency
                ?? $row->currency
                ?? ''
            ));
            $rowGross = (float) (
                $row->gross_amount
                ?? $row->paid_amount
                ?? $row->amount
                ?? 0
            );

            return $rowCurrency === $currency
                && abs($rowGross - $gross) < 0.01;
        });

        abort_if(
            ! $matched,
            422,
            'No paid Stripe request matched the supplied reference, currency and gross amount.'
        );

        return $matched;
    }

    private function statementActualFee(
        int $transactionId,
        string $currency
    ): object {
        abort_unless(
            Schema::hasTable('finance_bank_transactions')
            && Schema::hasTable('finance_bank_statement_imports'),
            503,
            'Bank statement imports are unavailable.'
        );

        $transaction = DB::table('finance_bank_transactions as transaction')
            ->join(
                'finance_bank_statement_imports as statement',
                'statement.id',
                '=',
                'transaction.import_id'
            )
            ->where('transaction.id', $transactionId)
            ->first([
                'transaction.id as bank_transaction_id',
                'transaction.transaction_date',
                'transaction.description',
                'transaction.reference',
                'transaction.money_out',
                'transaction.currency',
                'transaction.status',
                'statement.id as statement_import_id',
                'statement.bank_name',
                'statement.account_name',
                'statement.account_last4',
            ]);

        abort_if(! $transaction, 404, 'Bank statement transaction not found.');
        abort_unless(
            $transaction->status === 'unmatched',
            422,
            'Only an unmatched bank statement transaction can supply an actual charge.'
        );
        abort_unless(
            (float) $transaction->money_out > 0,
            422,
            'Selected statement transaction is not a bank debit charge.'
        );
        abort_unless(
            strtoupper((string) $transaction->currency) === $currency,
            422,
            'Statement charge currency does not match the journal currency.'
        );
        abort_unless(
            $this->looksLikeStatementCharge($transaction),
            422,
            'Selected statement transaction is not identified as a bank charge or fee.'
        );

        return $transaction;
    }

    private function looksLikeStatementCharge(object $transaction): bool
    {
        $text = strtolower(
            (string) ($transaction->description ?? '')
            .' '
            .(string) ($transaction->reference ?? '')
        );

        return preg_match(
            '/\bcharges?\b|\bfees?\b|\bcommission\b|non-gbp trans/i',
            $text
        ) === 1;
    }

    private function serializeActualSource(object $actual): array
    {
        if (property_exists($actual, 'bank_transaction_id')) {
            return [
                'type' => 'bank_statement',
                'bank_transaction_id' => (int) $actual->bank_transaction_id,
                'statement_import_id' => (int) $actual->statement_import_id,
                'bank_name' => $actual->bank_name,
                'account_name' => $actual->account_name,
                'account_last4' => $actual->account_last4,
                'transaction_date' => $actual->transaction_date,
                'description' => $actual->description,
                'reference' => $actual->reference,
            ];
        }

        return [
            'type' => 'stripe_balance_transaction',
            'payment_link_request_id' => (int) $actual->id,
            'request_no' => $actual->request_no,
            'stripe_payment_intent_id' => $actual->stripe_payment_intent_id,
            'balance_transaction_id' => $actual->balance_transaction_id,
        ];
    }

    private function lineTemplate(
        string $direction,
        int $providerHeadId,
        int $chargeHeadId,
        float $gross,
        float $fee,
        float $bankMovement
    ): array {
        if ($direction === 'incoming') {
            return [
                'debit_lines' => array_values(array_filter([
                    [
                        'role' => 'provider',
                        'transaction_head_id' => $providerHeadId,
                        'amount' => number_format($bankMovement, 2, '.', ''),
                    ],
                    $fee > 0 ? [
                        'role' => 'bank_charge',
                        'transaction_head_id' => $chargeHeadId,
                        'amount' => number_format($fee, 2, '.', ''),
                    ] : null,
                ])),
                'credit_lines' => [[
                    'role' => 'counterpart',
                    'transaction_head_id' => null,
                    'amount' => number_format($gross, 2, '.', ''),
                ]],
            ];
        }

        return [
            'debit_lines' => array_values(array_filter([
                [
                    'role' => 'counterpart',
                    'transaction_head_id' => null,
                    'amount' => number_format($gross, 2, '.', ''),
                ],
                $fee > 0 ? [
                    'role' => 'bank_charge',
                    'transaction_head_id' => $chargeHeadId,
                    'amount' => number_format($fee, 2, '.', ''),
                ] : null,
            ])),
            'credit_lines' => [[
                'role' => 'provider',
                'transaction_head_id' => $providerHeadId,
                'amount' => number_format($bankMovement, 2, '.', ''),
            ]],
        ];
    }

    private function loadRule(int $ruleId): array
    {
        $rule = DB::table('finance_bank_charge_rules as rules')
            ->join(
                'finance_transaction_heads as provider',
                'provider.id',
                '=',
                'rules.provider_head_id'
            )
            ->join(
                'finance_transaction_heads as charge',
                'charge.id',
                '=',
                'rules.charge_head_id'
            )
            ->where('rules.id', $ruleId)
            ->first([
                'rules.*',
                'provider.name as provider_name',
                'charge.name as charge_head_name',
            ]);

        abort_if(! $rule, 404, 'Bank charge rule not found.');

        return $this->serializeRule($rule);
    }

    private function serializeRule(object $rule): array
    {
        return [
            ...(array) $rule,
            'id' => (int) $rule->id,
            'provider_head_id' => (int) $rule->provider_head_id,
            'charge_head_id' => (int) $rule->charge_head_id,
            'percentage_rate' => number_format((float) $rule->percentage_rate, 4, '.', ''),
            'fixed_fee' => number_format((float) $rule->fixed_fee, 2, '.', ''),
            'minimum_fee' => $rule->minimum_fee === null
                ? null
                : number_format((float) $rule->minimum_fee, 2, '.', ''),
            'maximum_fee' => $rule->maximum_fee === null
                ? null
                : number_format((float) $rule->maximum_fee, 2, '.', ''),
            'priority' => (int) $rule->priority,
            'is_active' => (bool) $rule->is_active,
        ];
    }

    private function audit(
        Request $request,
        ?int $ruleId,
        string $action,
        ?array $before,
        ?array $after
    ): void {
        DB::table('finance_bank_charge_rule_audits')->insert([
            'rule_id' => $ruleId,
            'action' => $action,
            'before_data' => $before === null
                ? null
                : json_encode($before, JSON_THROW_ON_ERROR),
            'after_data' => $after === null
                ? null
                : json_encode($after, JSON_THROW_ON_ERROR),
            'created_by' => $request->user()?->id,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 2000),
            'created_at' => now(),
        ]);
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(
            $request->user()
            && in_array($this->role($request), self::FINANCE_ROLES, true),
            403,
            'Finance access required.'
        );
    }

    private function authorizeManager(Request $request): void
    {
        $this->authorizeFinance($request);

        abort_unless(
            $this->canManage($request),
            403,
            'Admin permission is required to manage bank charge rules.'
        );
    }

    private function canManage(Request $request): bool
    {
        return in_array($this->role($request), self::MANAGER_ROLES, true);
    }

    private function role(Request $request): string
    {
        return (string) RbacService::normalizeRole(
            $request->user()?->role
        );
    }

    private function ensureAvailable(): void
    {
        abort_unless(
            Schema::hasTable('finance_bank_charge_rules')
            && Schema::hasTable('finance_bank_charge_rule_audits')
            && Schema::hasTable('finance_transaction_heads'),
            503,
            'Bank charge rule migration has not been applied.'
        );
    }
}
