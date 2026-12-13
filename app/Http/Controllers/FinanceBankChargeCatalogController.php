<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FinanceBankChargeCatalogController extends Controller
{
    private const FINANCE_ROLES = [
        'Super Admin',
        'Admin',
        'Finance',
        'Finance Team',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);

        $catalog = config('finance-bank-charge-catalog');

        abort_unless(is_array($catalog), 503, 'Bank charge catalogue is unavailable.');

        $providers = DB::table('finance_transaction_heads')
            ->where('is_active', true)
            ->where(function ($query): void {
                $query
                    ->where('account_type', 'bank')
                    ->orWhere(function ($names): void {
                        $names
                            ->where('name', 'like', '%Stripe%')
                            ->orWhere('name', 'like', '%Square%')
                            ->orWhere('name', 'like', '%PDQ%')
                            ->orWhere('name', 'like', '%Card One%');
                    });
            })
            ->whereNotIn('name', ['Bank Charges', 'Bank Charges Payable'])
            ->orderBy('name')
            ->get(['id', 'name', 'account_type', 'normal_balance'])
            ->map(fn (object $head): array => $this->providerPayload($head, $catalog))
            ->values();

        return response()->json([
            'version' => $catalog['version'] ?? '2.0.0',
            'verified_on' => $catalog['verified_on'] ?? null,
            'data' => $providers,
            'policy' => [
                'public_tariff_requires_plan_selection' => true,
                'custom_charge_requires_exact_value_and_reference' => true,
                'guessed_rates_allowed' => false,
            ],
        ]);
    }

    public function calculate(Request $request): JsonResponse
    {
        $this->authorizeFinance($request);

        $data = $request->validate([
            'provider_head_id' => ['required', 'integer', 'min:1'],
            'plan_key' => ['required', 'string', 'max:100'],
            'fee_key' => ['required', 'string', 'max:120'],
            'direction' => ['required', 'in:incoming,outgoing'],
            'gross_amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'],
            'currency' => ['nullable', 'string', 'size:3'],
            'usage_count_before' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'usage_amount_before' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:9999999'],
            'actual_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'actual_reference' => ['nullable', 'string', 'max:190'],
        ]);

        $catalog = config('finance-bank-charge-catalog');

        abort_unless(is_array($catalog), 503, 'Bank charge catalogue is unavailable.');

        $head = DB::table('finance_transaction_heads')
            ->where('id', (int) $data['provider_head_id'])
            ->where('is_active', true)
            ->first(['id', 'name', 'account_type', 'normal_balance']);

        abort_if(! $head, 404, 'Bank or payment-provider head not found.');

        $provider = $this->providerPayload($head, $catalog);
        $plan = collect($provider['plans'])
            ->firstWhere('key', $data['plan_key']);

        abort_if(! $plan, 422, 'Select a valid plan for this provider.');

        $feeRule = collect($plan['fees'] ?? [])
            ->firstWhere('key', $data['fee_key']);

        abort_if(! $feeRule, 422, 'Select a valid charge type for this plan.');

        $ruleDirection = $feeRule['direction'] ?? 'both';

        abort_unless(
            $ruleDirection === 'both' || $ruleDirection === $data['direction'],
            422,
            'Selected charge type does not support this direction.'
        );

        abort_if(
            ($feeRule['method'] ?? null) === 'actual_stripe',
            422,
            'Stripe must use its recorded balance-transaction fee.'
        );

        $gross = round((float) $data['gross_amount'], 2);
        $calculation = $this->calculateFee($feeRule, $data, $gross);
        $fee = round($calculation['fee'], 2);

        abort_if(
            $data['direction'] === 'incoming' && $fee > $gross,
            422,
            'The charge cannot exceed an incoming gross amount.'
        );

        $chargeHeadId = DB::table('finance_transaction_heads')
            ->where('name', 'Bank Charges')
            ->where('is_active', true)
            ->value('id');

        abort_if(! $chargeHeadId, 503, 'Active Bank Charges head is unavailable.');

        $bankMovement = $data['direction'] === 'incoming'
            ? $gross - $fee
            : $gross + $fee;

        $currency = strtoupper((string) ($data['currency'] ?? 'GBP'));
        $isActual = ($feeRule['method'] ?? null) === 'actual';

        return response()->json([
            'data' => [
                'provider_head_id' => (int) $head->id,
                'provider_name' => $head->name,
                'plan_key' => $plan['key'],
                'plan_name' => $plan['label'],
                'fee_key' => $feeRule['key'],
                'fee_name' => $feeRule['label'],
                'direction' => $data['direction'],
                'currency' => $currency,
                'gross_amount' => number_format($gross, 2, '.', ''),
                'bank_charge' => number_format($fee, 2, '.', ''),
                'bank_movement' => number_format($bankMovement, 2, '.', ''),
                'calculation' => $calculation['details'],
                'source' => [
                    'type' => $isActual ? 'manual_exact' : 'official_public_tariff',
                    'label' => $provider['source_label'],
                    'url' => $provider['source_url'],
                    'verified_on' => $provider['verified_on'],
                    'actual_reference' => $isActual
                        ? trim((string) $data['actual_reference'])
                        : null,
                    'note' => $feeRule['note'] ?? null,
                ],
                'balanced_line_template' => $this->lineTemplate(
                    $data['direction'],
                    (int) $head->id,
                    (int) $chargeHeadId,
                    $gross,
                    $fee,
                    $bankMovement
                ),
            ],
        ]);
    }

    private function providerPayload(object $head, array $catalog): array
    {
        $configured = $catalog['providers'][$head->name] ?? null;
        $verifiedOn = $catalog['verified_on'] ?? null;

        if ($head->name === 'Stripe') {
            $plans = [[
                'key' => 'stripe_actual',
                'label' => 'Recorded Stripe transaction',
                'fees' => [[
                    'key' => 'recorded_fee',
                    'label' => 'Recorded balance-transaction fee',
                    'direction' => 'incoming',
                    'method' => 'actual_stripe',
                    'note' => 'Uses the exact Stripe fee stored with the paid payment request.',
                ]],
            ]];
        } elseif ($head->name === 'Revolut Bank' && is_array($configured)) {
            $plans = $this->revolutPlans($configured['plans'] ?? []);
        } elseif (is_array($configured)) {
            $plans = $configured['plans'] ?? [];
        } else {
            $plans = [];
        }

        $plans[] = $this->actualOnlyPlan();

        return [
            'id' => (int) $head->id,
            'name' => $head->name,
            'account_type' => $head->account_type,
            'normal_balance' => $head->normal_balance,
            'source_url' => $configured['source_url'] ?? null,
            'source_label' => $configured['source_label']
                ?? 'Actual statement or provider contract',
            'verified_on' => $configured ? $verifiedOn : null,
            'has_public_tariff' => (bool) $configured,
            'plans' => array_values($plans),
        ];
    }

    private function actualOnlyPlan(): array
    {
        return [
            'key' => 'actual_only',
            'label' => 'Actual statement / custom contract',
            'fees' => [[
                'key' => 'manual_actual',
                'label' => 'Exact charge from statement or contract',
                'direction' => 'both',
                'method' => 'actual',
                'note' => 'Enter the exact charge and its statement, invoice or contract reference.',
            ]],
        ];
    }

    private function revolutPlans(array $plans): array
    {
        return collect($plans)->map(function (array $plan): array {
            if ($plan['custom'] ?? false) {
                return [
                    'key' => $plan['key'],
                    'label' => $plan['label'],
                    'fees' => [[
                        'key' => 'enterprise_actual',
                        'label' => 'Exact Enterprise contract charge',
                        'direction' => 'both',
                        'method' => 'actual',
                    ]],
                ];
            }

            $monthlyFee = match ($plan['key']) {
                'basic' => 10,
                'grow' => 35,
                'scale' => 125,
            };

            $international = (int) $plan['free_international'];

            return [
                'key' => $plan['key'],
                'label' => $plan['label'],
                'fees' => [
                    ['key' => 'monthly_plan', 'label' => 'Monthly plan fee', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => $monthlyFee],
                    ['key' => 'revolut_transfer', 'label' => 'Revolut-to-Revolut transfer', 'direction' => 'both', 'method' => 'free'],
                    ['key' => 'uk_domestic', 'label' => 'UK domestic payment', 'direction' => 'outgoing', 'method' => 'count_allowance_fixed', 'fixed' => 0.20, 'free_count' => (int) $plan['free_domestic'], 'requires_usage_count' => true],
                    $international > 0
                        ? ['key' => 'international', 'label' => 'International payment', 'direction' => 'outgoing', 'method' => 'count_allowance_fixed', 'fixed' => 5, 'free_count' => $international, 'requires_usage_count' => true]
                        : ['key' => 'international', 'label' => 'International payment', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 5],
                    ['key' => 'swift_our', 'label' => 'Guaranteed SWIFT (OUR)', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 20],
                    ['key' => 'ach', 'label' => 'ACH transfer', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 0.2, 'min' => 0.50],
                    ['key' => 'atm', 'label' => 'ATM withdrawal', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 2],
                    ['key' => 'online_domestic', 'label' => 'Online card — domestic Mastercard/Visa', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 1, 'fixed' => 0.20],
                    ['key' => 'online_amex', 'label' => 'Online card — domestic American Express', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 1.7, 'fixed' => 0.20],
                    ['key' => 'online_other', 'label' => 'Online card — other card', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 2.8, 'fixed' => 0.20],
                    ['key' => 'revolut_pay_online', 'label' => 'Revolut Pay online', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 1, 'fixed' => 0.20],
                    ['key' => 'open_banking', 'label' => 'Open Banking', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 1, 'fixed' => 0.20, 'percent_cap' => 5],
                    ['key' => 'in_person_domestic', 'label' => 'In-person — domestic Mastercard/Visa', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 0.8, 'fixed' => 0.02],
                    ['key' => 'in_person_amex', 'label' => 'In-person — domestic American Express', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 1.7, 'fixed' => 0.02],
                    ['key' => 'in_person_other', 'label' => 'In-person — other card', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 2.6, 'fixed' => 0.02],
                    ['key' => 'fx_over_allowance', 'label' => 'FX amount over monthly allowance', 'direction' => 'both', 'method' => 'amount_allowance_percentage', 'rate' => 0.6, 'free_amount' => (float) $plan['free_fx'], 'requires_usage_amount' => true],
                    ['key' => 'fx_outside_hours', 'label' => 'FX outside market hours', 'direction' => 'both', 'method' => 'percentage', 'rate' => 1],
                    ['key' => 'chargeback_gbp', 'label' => 'Successful chargeback — GBP', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 15],
                    ['key' => 'arbitration_loss_gbp', 'label' => 'Arbitration loss — UK base currency', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 475],
                ],
            ];
        })->values()->all();
    }

    private function calculateFee(array $rule, array $data, float $gross): array
    {
        $method = $rule['method'] ?? null;
        $rate = (float) ($rule['rate'] ?? 0);
        $fixed = (float) ($rule['fixed'] ?? 0);
        $percentageComponent = $gross * $rate / 100;
        $details = [
            'method' => $method,
            'percentage_rate' => $rate,
            'fixed_fee' => $fixed,
            'chargeable_amount' => number_format($gross, 2, '.', ''),
        ];

        if (isset($rule['percent_cap'])) {
            $percentageComponent = min(
                $percentageComponent,
                (float) $rule['percent_cap']
            );
            $details['percentage_component_cap'] = (float) $rule['percent_cap'];
        }

        $fee = match ($method) {
            'free' => 0,
            'fixed' => $fixed,
            'percentage' => $percentageComponent,
            'combined' => $percentageComponent + $fixed,
            'fixed_plus_unit' => $this->fixedPlusUnit($rule, $data, $details),
            'count_allowance_fixed' => $this->countAllowance(
                $rule,
                $data,
                $fixed,
                $details
            ),
            'count_allowance_percentage' => $this->countAllowance(
                $rule,
                $data,
                $percentageComponent + $fixed,
                $details
            ),
            'amount_allowance_percentage' => $this->amountAllowance(
                $rule,
                $data,
                $gross,
                $details
            ),
            'sum_components' => $this->sumComponents($rule, $gross, $details),
            'actual' => $this->actualFee($data, $details),
            default => abort(422, 'Unsupported catalogue calculation method.'),
        };

        if ($method !== 'free' && $method !== 'actual') {
            if (isset($rule['min']) && $fee > 0) {
                $fee = max($fee, (float) $rule['min']);
                $details['minimum_fee'] = (float) $rule['min'];
            }

            if (isset($rule['max'])) {
                $fee = min($fee, (float) $rule['max']);
                $details['maximum_fee'] = (float) $rule['max'];
            }
        }

        $details['unrounded_fee'] = $fee;

        return [
            'fee' => $fee,
            'details' => $details,
        ];
    }

    private function countAllowance(
        array $rule,
        array $data,
        float $charge,
        array &$details
    ): float {
        abort_if(
            ! array_key_exists('usage_count_before', $data)
                || $data['usage_count_before'] === null,
            422,
            'Enter how many allowance transactions were already used this month.'
        );

        $used = (int) $data['usage_count_before'];
        $free = (int) ($rule['free_count'] ?? 0);
        $details['free_count'] = $free;
        $details['usage_count_before'] = $used;

        return $used < $free ? 0 : $charge;
    }

    private function amountAllowance(
        array $rule,
        array $data,
        float $gross,
        array &$details
    ): float {
        abort_if(
            ! array_key_exists('usage_amount_before', $data)
                || $data['usage_amount_before'] === null,
            422,
            'Enter the allowance amount already used this month.'
        );

        $used = (float) $data['usage_amount_before'];
        $free = (float) ($rule['free_amount'] ?? 0);
        $remaining = max(0, $free - $used);
        $chargeable = max(0, $gross - $remaining);
        $rate = (float) ($rule['rate'] ?? 0);

        $details['free_amount'] = number_format($free, 2, '.', '');
        $details['usage_amount_before'] = number_format($used, 2, '.', '');
        $details['remaining_allowance'] = number_format($remaining, 2, '.', '');
        $details['chargeable_amount'] = number_format($chargeable, 2, '.', '');

        return $chargeable * $rate / 100;
    }

    private function fixedPlusUnit(array $rule, array $data, array &$details): float
    {
        abort_if(
            ! array_key_exists('quantity', $data) || $data['quantity'] === null,
            422,
            'Enter the item quantity for this charge.'
        );

        $quantity = (int) $data['quantity'];
        $unitFee = (float) ($rule['unit_fee'] ?? 0);
        $details['quantity'] = $quantity;
        $details['unit_fee'] = $unitFee;

        return (float) ($rule['fixed'] ?? 0) + ($quantity * $unitFee);
    }

    private function sumComponents(array $rule, float $gross, array &$details): float
    {
        $total = 0;
        $components = [];

        foreach ($rule['components'] ?? [] as $component) {
            $value = $gross * (float) ($component['rate'] ?? 0) / 100;

            if (isset($component['min'])) {
                $value = max($value, (float) $component['min']);
            }

            if (isset($component['max'])) {
                $value = min($value, (float) $component['max']);
            }

            $total += $value;
            $components[] = [
                'rate' => (float) ($component['rate'] ?? 0),
                'minimum' => $component['min'] ?? null,
                'maximum' => $component['max'] ?? null,
                'amount' => $value,
            ];
        }

        $details['components'] = $components;

        return $total;
    }

    private function actualFee(array $data, array &$details): float
    {
        abort_if(
            ! array_key_exists('actual_fee', $data) || $data['actual_fee'] === null,
            422,
            'Enter the exact statement or contract charge.'
        );

        $reference = trim((string) ($data['actual_reference'] ?? ''));

        abort_if(
            mb_strlen($reference) < 3,
            422,
            'Enter the statement, invoice or contract reference for this exact charge.'
        );

        $details['actual_reference'] = $reference;

        return (float) $data['actual_fee'];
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
                    ['role' => 'provider', 'transaction_head_id' => $providerHeadId, 'amount' => number_format($bankMovement, 2, '.', '')],
                    $fee > 0 ? ['role' => 'bank_charge', 'transaction_head_id' => $chargeHeadId, 'amount' => number_format($fee, 2, '.', '')] : null,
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
                ['role' => 'counterpart', 'transaction_head_id' => null, 'amount' => number_format($gross, 2, '.', '')],
                $fee > 0 ? ['role' => 'bank_charge', 'transaction_head_id' => $chargeHeadId, 'amount' => number_format($fee, 2, '.', '')] : null,
            ])),
            'credit_lines' => [[
                'role' => 'provider',
                'transaction_head_id' => $providerHeadId,
                'amount' => number_format($bankMovement, 2, '.', ''),
            ]],
        ];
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

    private function role(Request $request): string
    {
        return (string) RbacService::normalizeRole($request->user()?->role);
    }
}
