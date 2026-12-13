<?php

return [
    'version' => '2.0.0',
    'verified_on' => '2026-08-18',

    'providers' => [
        'ANNA Bank' => [
            'source_url' => 'https://anna.money/pricing/',
            'source_label' => 'ANNA Business account pricing',
            'plans' => [
                [
                    'key' => 'free',
                    'label' => 'Free',
                    'fees' => [
                        ['key' => 'incoming_payments', 'label' => 'Incoming payments over monthly allowance', 'direction' => 'incoming', 'method' => 'amount_allowance_percentage', 'rate' => 0.95, 'free_amount' => 1000, 'requires_usage_amount' => true, 'note' => 'First £1,000 incoming each month is free, then 0.95%.'],
                        ['key' => 'outgoing_transfer', 'label' => 'Outgoing transfer', 'direction' => 'outgoing', 'method' => 'free', 'note' => 'Unlimited outgoing transfers.'],
                        ['key' => 'atm_withdrawal', 'label' => 'ATM withdrawal', 'direction' => 'outgoing', 'method' => 'free', 'note' => 'Free ATM withdrawals.'],
                        ['key' => 'swift_fx', 'label' => 'SWIFT currency conversion', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 1, 'note' => '1% currency conversion fee.'],
                    ],
                ],
                [
                    'key' => 'grow',
                    'label' => 'Grow',
                    'fees' => [
                        ['key' => 'local_transfer', 'label' => 'Local transfer', 'direction' => 'both', 'method' => 'count_allowance_fixed', 'fixed' => 0.27, 'free_count' => 15, 'requires_usage_count' => true, 'note' => '15 transfers per month are free, then 27p each.'],
                        ['key' => 'atm_withdrawal', 'label' => 'ATM withdrawal', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 1.5, 'min' => 1, 'note' => '1.5%, minimum £1.'],
                        ['key' => 'swift_payment', 'label' => 'SWIFT payment', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 5],
                        ['key' => 'swift_fx', 'label' => 'SWIFT currency conversion', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 1],
                        ['key' => 'chaps', 'label' => 'CHAPS payment', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 5],
                        ['key' => 'payment_link', 'label' => 'Payment-link receipt', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 1],
                    ],
                ],
                [
                    'key' => 'business',
                    'label' => 'Business',
                    'fees' => [
                        ['key' => 'local_transfer', 'label' => 'Local transfer', 'direction' => 'both', 'method' => 'count_allowance_fixed', 'fixed' => 0.20, 'free_count' => 60, 'requires_usage_count' => true, 'note' => '60 transfers per month are free, then 20p each.'],
                        ['key' => 'atm_withdrawal', 'label' => 'ATM withdrawal', 'direction' => 'outgoing', 'method' => 'count_allowance_percentage', 'rate' => 1, 'min' => 1, 'free_count' => 3, 'requires_usage_count' => true, 'note' => '3 withdrawals per month are free, then 1%, minimum £1.'],
                        ['key' => 'swift_payment', 'label' => 'SWIFT payment', 'direction' => 'outgoing', 'method' => 'count_allowance_fixed', 'fixed' => 5, 'free_count' => 2, 'requires_usage_count' => true],
                        ['key' => 'swift_fx', 'label' => 'SWIFT currency conversion', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 1],
                        ['key' => 'chaps', 'label' => 'CHAPS payment', 'direction' => 'outgoing', 'method' => 'count_allowance_fixed', 'fixed' => 5, 'free_count' => 2, 'requires_usage_count' => true],
                        ['key' => 'payment_link', 'label' => 'Payment-link receipt', 'direction' => 'incoming', 'method' => 'amount_allowance_percentage', 'rate' => 0.5, 'free_amount' => 200, 'requires_usage_amount' => true, 'note' => 'First £200 received by payment link each month is free, then 0.5%.'],
                    ],
                ],
                [
                    'key' => 'big_business',
                    'label' => 'Big Business',
                    'fees' => [
                        ['key' => 'local_transfer', 'label' => 'Local transfer', 'direction' => 'both', 'method' => 'free'],
                        ['key' => 'atm_withdrawal', 'label' => 'ATM withdrawal', 'direction' => 'outgoing', 'method' => 'free'],
                        ['key' => 'swift_payment', 'label' => 'SWIFT payment', 'direction' => 'outgoing', 'method' => 'count_allowance_fixed', 'fixed' => 5, 'free_count' => 4, 'requires_usage_count' => true],
                        ['key' => 'swift_fx', 'label' => 'SWIFT currency conversion', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 0.5],
                        ['key' => 'chaps', 'label' => 'CHAPS payment', 'direction' => 'outgoing', 'method' => 'free'],
                        ['key' => 'payment_link', 'label' => 'Payment-link receipt', 'direction' => 'incoming', 'method' => 'free'],
                    ],
                ],
            ],
        ],

        'Lloyd Bank' => [
            'source_url' => 'https://www.lloydsbank.com/assets/assets-business-banking/pdfs/lb-account-charges-and-processing-times.pdf',
            'source_label' => 'Lloyds Account Charges and Processing Times — July 2026',
            'plans' => [[
                'key' => 'business_account',
                'label' => 'Business Account',
                'fees' => [
                    ['key' => 'monthly_fee', 'label' => 'Monthly account fee after introductory period', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 10],
                    ['key' => 'electronic_in', 'label' => 'Electronic payment in', 'direction' => 'incoming', 'method' => 'free'],
                    ['key' => 'electronic_out', 'label' => 'Electronic payment out', 'direction' => 'outgoing', 'method' => 'free'],
                    ['key' => 'cash_in_machine', 'label' => 'Cash paid in — deposit machine', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 0.85, 'note' => '£0.85 for every £100. Monthly invoice rounding remains subject to Lloyds billing.'],
                    ['key' => 'cash_in_counter', 'label' => 'Cash paid in — counter/ATM/Post Office', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 1.60, 'note' => '£1.60 for every £100. Monthly invoice rounding remains subject to Lloyds billing.'],
                    ['key' => 'cash_out_counter', 'label' => 'Cash withdrawn — counter/Post Office', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 1.60],
                    ['key' => 'credit_branch', 'label' => 'Credit paid in — branch/ATM', 'direction' => 'incoming', 'method' => 'fixed', 'fixed' => 0.85],
                    ['key' => 'cheque_in_machine', 'label' => 'Cheque paid in — machine/app', 'direction' => 'incoming', 'method' => 'fixed', 'fixed' => 0.85],
                    ['key' => 'cheque_in_counter', 'label' => 'Cheque paid in — counter/third party', 'direction' => 'incoming', 'method' => 'fixed', 'fixed' => 1.20],
                    ['key' => 'cheque_out', 'label' => 'Cheque paid out', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 1.20],
                    ['key' => 'bacs_file', 'label' => 'BACS file and items', 'direction' => 'outgoing', 'method' => 'fixed_plus_unit', 'fixed' => 5.50, 'unit_fee' => 0.15, 'requires_quantity' => true, 'quantity_label' => 'BACS item count'],
                    ['key' => 'chaps', 'label' => 'CHAPS payment', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 30],
                    ['key' => 'international_online', 'label' => 'International payment — online', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 15],
                    ['key' => 'international_branch', 'label' => 'International payment — branch/manual', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 28],
                    ['key' => 'sepa', 'label' => 'SEPA credit transfer', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 5],
                    ['key' => 'international_in_up_to_100', 'label' => 'International receipt up to £100', 'direction' => 'incoming', 'method' => 'fixed', 'fixed' => 2],
                    ['key' => 'international_in_over_100', 'label' => 'International receipt over £100', 'direction' => 'incoming', 'method' => 'fixed', 'fixed' => 7],
                    ['key' => 'card_fx', 'label' => 'Business card non-sterling transaction', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 2.75],
                    ['key' => 'non_euro_atm_fx', 'label' => 'Non-Euro overseas ATM withdrawal', 'direction' => 'outgoing', 'method' => 'sum_components', 'components' => [['rate' => 2.75], ['rate' => 1.5, 'min' => 1.50]], 'note' => '2.75% conversion plus 1.5% cash fee, minimum £1.50 on the cash-fee component. ATM owner fees are not included.'],
                    ['key' => 'unauthorised_overdraft_month', 'label' => 'Unauthorised overdraft monthly fee', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 12],
                    ['key' => 'returned_item', 'label' => 'Returned item', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 7],
                ],
            ]],
        ],

        'Revolut Bank' => [
            'source_url' => 'https://www.revolut.com/legal/business-fees-all-plans-current/',
            'source_label' => 'Revolut Business Fees — All Plans (Current)',
            'plans' => [
                [
                    'key' => 'basic',
                    'label' => 'Basic',
                    'free_domestic' => 10,
                    'free_international' => 0,
                    'free_fx' => 1000,
                ],
                [
                    'key' => 'grow',
                    'label' => 'Grow',
                    'free_domestic' => 100,
                    'free_international' => 5,
                    'free_fx' => 15000,
                ],
                [
                    'key' => 'scale',
                    'label' => 'Scale',
                    'free_domestic' => 1000,
                    'free_international' => 25,
                    'free_fx' => 60000,
                ],
                [
                    'key' => 'enterprise',
                    'label' => 'Enterprise — custom contract',
                    'custom' => true,
                ],
            ],
        ],

        'Square' => [
            'source_url' => 'https://squareup.com/gb/en/legal/general/fees',
            'source_label' => 'Square UK Fee Schedule — updated 2 February 2026',
            'plans' => [[
                'key' => 'standard',
                'label' => 'Standard public processing rates',
                'fees' => [
                    ['key' => 'card_present_uk', 'label' => 'Card present — UK card', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 1.75],
                    ['key' => 'card_present_non_uk', 'label' => 'Card present — non-UK card', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 3.25, 'note' => '1.75% base plus the published 1.5% international transaction fee.'],
                    ['key' => 'online_uk', 'label' => 'Online payment — UK card', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 1.4, 'fixed' => 0.25],
                    ['key' => 'online_non_uk', 'label' => 'Online payment — non-UK card', 'direction' => 'incoming', 'method' => 'combined', 'rate' => 2.5, 'fixed' => 0.25],
                    ['key' => 'invoice_or_manual_uk', 'label' => 'Invoice / Virtual Terminal / manual — UK card', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 2.5],
                    ['key' => 'invoice_or_manual_non_uk', 'label' => 'Invoice / Virtual Terminal / manual — non-UK card', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 4.0, 'note' => '2.5% base plus the published 1.5% international transaction fee.'],
                    ['key' => 'instant_transfer', 'label' => 'Instant transfer of Square balance', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 1.5, 'note' => 'Applied to the balance after card transaction fees. Enter that balance as Gross Amount.'],
                ],
            ]],
        ],

        'Card One' => [
            'source_url' => 'https://cardonemoney.com/business/pricing',
            'source_label' => 'Card One Money Business pricing',
            'plans' => [
                [
                    'key' => 'business',
                    'label' => 'Business',
                    'fees' => [
                        ['key' => 'monthly_fee', 'label' => 'Monthly fee after transaction-fee offset', 'direction' => 'outgoing', 'method' => 'actual', 'note' => 'Maximum £12.50; transactional fees are deducted from this charge. Enter the exact statement debit.'],
                        ['key' => 'standing_order_dd', 'label' => 'Standing order / Direct Debit paid out', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 0.30],
                        ['key' => 'foreign_currency', 'label' => 'Foreign-currency card transaction', 'direction' => 'outgoing', 'method' => 'percentage', 'rate' => 2.75],
                        ['key' => 'cheque_credit', 'label' => 'Cheque credit', 'direction' => 'incoming', 'method' => 'percentage', 'rate' => 0.75, 'min' => 0.50, 'note' => 'Provider may cap this per deposit; use actual mode when the cap applies.'],
                        ['key' => 'additional_card', 'label' => 'Additional card monthly fee', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 5],
                        ['key' => 'replacement_card', 'label' => 'Replacement card', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 3.95],
                        ['key' => 'card_to_account', 'label' => 'Card-to-account transfer by phone', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 5],
                        ['key' => 'atm_uk', 'label' => 'ATM withdrawal — UK', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 1.50],
                        ['key' => 'atm_outside_uk', 'label' => 'ATM withdrawal — outside UK', 'direction' => 'outgoing', 'method' => 'combined', 'rate' => 2.75, 'fixed' => 3],
                        ['key' => 'online_next_day', 'label' => 'Online payment — next day', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 0.30],
                        ['key' => 'online_same_day', 'label' => 'Online payment — same day', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 7.50],
                        ['key' => 'phone_next_day', 'label' => 'Phone payment — next day', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 3.50],
                        ['key' => 'phone_same_day', 'label' => 'Phone payment — same day', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 10],
                        ['key' => 'chaps', 'label' => 'CHAPS payment', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 30],
                        ['key' => 'electronic_credit', 'label' => 'Electronic credit', 'direction' => 'incoming', 'method' => 'fixed', 'fixed' => 0.30],
                        ['key' => 'international_in', 'label' => 'International payment in', 'direction' => 'incoming', 'method' => 'fixed', 'fixed' => 10],
                        ['key' => 'international_out', 'label' => 'International payment out', 'direction' => 'outgoing', 'method' => 'fixed', 'fixed' => 30],
                    ],
                ],
                [
                    'key' => 'corporate',
                    'label' => 'Corporate — custom contract',
                    'custom' => true,
                ],
            ],
        ],
    ],
];
