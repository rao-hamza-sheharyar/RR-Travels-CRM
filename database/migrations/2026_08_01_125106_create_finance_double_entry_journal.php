<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'finance_transaction_heads',
            function (Blueprint $table): void {
                $table->id();

                $table->string(
                    'code',
                    40
                )->nullable()->unique();

                $table->string(
                    'name',
                    190
                )->unique();

                $table->string(
                    'account_type',
                    32
                );

                $table->string(
                    'normal_balance',
                    10
                );

                $table->boolean(
                    'is_active'
                )->default(true);

                $table->string(
                    'system_key',
                    100
                )->nullable()->unique();

                $table->text(
                    'notes'
                )->nullable();

                $table->foreignId(
                    'created_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->foreignId(
                    'updated_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamps();

                $table->index(
                    [
                        'is_active',
                        'name',
                    ],
                    'finance_head_active_name_index'
                );

                $table->index(
                    'account_type',
                    'finance_head_type_index'
                );
            }
        );

        Schema::create(
            'finance_journal_entries',
            function (Blueprint $table): void {
                $table->id();

                $table->string(
                    'entry_no',
                    40
                )->nullable()->unique();

                $table->date(
                    'transaction_date'
                );

                $table->foreignId(
                    'booking_id'
                )
                    ->nullable()
                    ->constrained('bookings')
                    ->nullOnDelete();

                $table->string(
                    'reference',
                    190
                )->nullable();

                $table->string(
                    'authorization',
                    190
                );

                $table->text(
                    'description'
                );

                $table->decimal(
                    'total_debit',
                    15,
                    2
                );

                $table->decimal(
                    'total_credit',
                    15,
                    2
                );

                $table->char(
                    'currency',
                    3
                )->default('GBP');

                $table->string(
                    'status',
                    20
                )->default('pending');

                $table->foreignId(
                    'created_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->foreignId(
                    'approved_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamp(
                    'approved_at'
                )->nullable();

                $table->foreignId(
                    'voided_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamp(
                    'voided_at'
                )->nullable();

                $table->text(
                    'void_reason'
                )->nullable();

                $table->timestamps();

                $table->index(
                    [
                        'status',
                        'transaction_date',
                    ],
                    'finance_journal_status_date_index'
                );

                $table->index(
                    'booking_id',
                    'finance_journal_booking_index'
                );
            }
        );

        Schema::create(
            'finance_journal_lines',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId(
                    'journal_entry_id'
                )
                    ->constrained(
                        'finance_journal_entries'
                    )
                    ->cascadeOnDelete();

                $table->unsignedSmallInteger(
                    'line_no'
                );

                $table->string(
                    'side',
                    10
                );

                $table->foreignId(
                    'transaction_head_id'
                )
                    ->constrained(
                        'finance_transaction_heads'
                    )
                    ->restrictOnDelete();

                $table->foreignId(
                    'booking_id'
                )
                    ->nullable()
                    ->constrained('bookings')
                    ->nullOnDelete();

                $table->string(
                    'booking_reference',
                    160
                )->nullable();

                $table->decimal(
                    'amount',
                    15,
                    2
                );

                $table->string(
                    'memo',
                    500
                )->nullable();

                $table->timestamps();

                $table->unique(
                    [
                        'journal_entry_id',
                        'line_no',
                    ],
                    'finance_journal_line_number_unique'
                );

                $table->index(
                    [
                        'transaction_head_id',
                        'side',
                    ],
                    'finance_journal_head_side_index'
                );

                $table->index(
                    'booking_id',
                    'finance_journal_line_booking_index'
                );
            }
        );

        $now = now();

        $heads = [
            ['Account Payable', 'liability', 'credit'],
            ['Account Receivable', 'asset', 'debit'],
            ['Accumulated Depreciation AC', 'asset', 'credit'],
            ['Adjustment Balance', 'other', 'debit'],
            ['Air Ticket Purchases', 'expense', 'debit'],
            ['Air Ticket Sales', 'income', 'credit'],
            ['Airline', 'supplier', 'credit'],
            ['Akbar Travels', 'supplier', 'credit'],
            ['ANNA Bank', 'bank', 'debit'],
            ['APC Charges', 'expense', 'debit'],
            ['APC Payable', 'liability', 'credit'],
            ['Bad Debts', 'expense', 'debit'],
            ['Bank Charges', 'expense', 'debit'],
            ['Bank Charges Payable', 'liability', 'credit'],
            ['Barclays PDQ', 'bank', 'debit'],
            ['Bing Ads', 'expense', 'debit'],
            ['Brightsun Bank', 'bank', 'debit'],
            ['Brightsun Card Charge', 'expense', 'debit'],
            ['Brightsun Office (Cash)', 'bank', 'debit'],
            ['Brightsun Travels', 'supplier', 'credit'],
            ['BT Payment (Online)', 'expense', 'debit'],
            ['Cab Purchases', 'expense', 'debit'],
            ['Cab Sales', 'income', 'credit'],
            ['Call Center Services', 'expense', 'debit'],
            ['Card Charges', 'expense', 'debit'],
            ['Card Charges Payable', 'liability', 'credit'],
            ['Card One', 'bank', 'debit'],
            ['Citibond Travels', 'supplier', 'credit'],
            ['CO Card', 'bank', 'debit'],
            ['Company Loan', 'liability', 'credit'],
            ['Company to Company Bank Transfer', 'bank', 'debit'],
            ['Corporation Tax', 'expense', 'debit'],
            ['Corporation Tax Liability', 'liability', 'credit'],
            ['Crystal Travels', 'supplier', 'credit'],
            ['Customer', 'customer', 'debit'],
            ['Depreciation', 'expense', 'debit'],
            ['Director Salary', 'expense', 'debit'],
            ['Drawings', 'equity', 'debit'],
            ['Euro Africa Office (Cash)', 'bank', 'debit'],
            ['Euro Africa Travels', 'supplier', 'credit'],
            ['Euro Card Charge', 'expense', 'debit'],
            ['GDS & IATA Fee', 'expense', 'debit'],
            ['GDS Charges', 'expense', 'debit'],
            ['GDS Charges FT', 'expense', 'debit'],
            ['GDS Charges RR', 'expense', 'debit'],
            ['Global Travel', 'supplier', 'credit'],
            ['Global Travel Card Charge', 'expense', 'debit'],
            ['Google Adwords', 'expense', 'debit'],
            ['Google Adwords RR', 'expense', 'debit'],
            ['Greaves Travels', 'supplier', 'credit'],
            ['Hotel Purchases', 'expense', 'debit'],
            ['Hotel Sales', 'income', 'credit'],
            ['Insurance', 'expense', 'debit'],
            ['Lloyd Bank', 'bank', 'debit'],
            ['Loan', 'liability', 'credit'],
            ['Master Fare', 'supplier', 'credit'],
            ['Office Insurance Charges', 'expense', 'debit'],
            ['Office Lease Payment', 'expense', 'debit'],
            ['Office Rent', 'expense', 'debit'],
            ['Online Ads Payment', 'expense', 'debit'],
            ['Other Incomes', 'income', 'credit'],
            ['Other Payments', 'expense', 'debit'],
            ['P&L Account', 'equity', 'credit'],
            ['Pakistan Bank Account', 'bank', 'debit'],
            ['Profit and Loss Account', 'equity', 'credit'],
            ['Profit on Bank Charges', 'income', 'credit'],
            ['Revinew', 'income', 'credit'],
            ['Revinue', 'income', 'credit'],
            ['Revolut Bank', 'bank', 'debit'],
            ['Rothak International - Alfalah Bank', 'bank', 'debit'],
            ['Share Capital', 'equity', 'credit'],
            ['Share Holder Dividend', 'equity', 'debit'],
            ['Skylords Barclays Bank', 'bank', 'debit'],
            ['Skylords Link Payments', 'bank', 'debit'],
            ['Skylords Travels', 'supplier', 'credit'],
            ['SOHO FT', 'supplier', 'credit'],
            ['Square', 'bank', 'debit'],
            ['Staff Salary', 'expense', 'debit'],
            ['Staff Tax', 'liability', 'credit'],
            ['Stripe', 'bank', 'debit'],
            ['Suspense Account', 'other', 'debit'],
            ['Tangible Fixed Assets', 'asset', 'debit'],
            ['Taxes & Fees', 'expense', 'debit'],
            ['UK Office Cash', 'bank', 'debit'],
            ['UK Office Misc Expenses', 'expense', 'debit'],
            ['Visa Charges', 'expense', 'debit'],
            ['Vonage', 'expense', 'debit'],
            ['Vonage FT', 'expense', 'debit'],
            ['Vonage RR', 'expense', 'debit'],
            ['Vonage SM', 'expense', 'debit'],
            ['Wave Tel', 'expense', 'debit'],
        ];

        DB::table(
            'finance_transaction_heads'
        )->insert(
            array_map(
                static fn (array $head): array => [
                    'name' => $head[0],
                    'account_type' => $head[1],
                    'normal_balance' => $head[2],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $heads
            )
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'finance_journal_lines'
        );

        Schema::dropIfExists(
            'finance_journal_entries'
        );

        Schema::dropIfExists(
            'finance_transaction_heads'
        );
    }
};
