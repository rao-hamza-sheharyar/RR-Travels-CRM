<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'finance_bank_statement_imports',
            function (Blueprint $table): void {
                $table->id();

                $table->string(
                    'original_filename',
                    255
                );

                $table->string(
                    'stored_path',
                    500
                );

                $table->char(
                    'checksum',
                    64
                )->unique();

                $table->string(
                    'file_type',
                    20
                );

                $table->string(
                    'bank_name',
                    160
                )->nullable();

                $table->string(
                    'account_name',
                    160
                )->nullable();

                $table->string(
                    'account_last4',
                    4
                )->nullable();

                $table->unsignedInteger(
                    'row_count'
                )->default(0);

                $table->unsignedInteger(
                    'duplicate_rows'
                )->default(0);

                $table->foreignId(
                    'imported_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamps();

                $table->index(
                    'created_at',
                    'finance_bank_import_created_index'
                );
            }
        );

        Schema::create(
            'finance_bank_transactions',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId(
                    'import_id'
                )
                    ->constrained(
                        'finance_bank_statement_imports'
                    )
                    ->cascadeOnDelete();

                $table->unsignedInteger(
                    'row_number'
                );

                $table->date(
                    'transaction_date'
                );

                $table->string(
                    'description',
                    500
                );

                $table->string(
                    'reference',
                    190
                )->nullable();

                $table->decimal(
                    'money_in',
                    15,
                    2
                )->default(0);

                $table->decimal(
                    'money_out',
                    15,
                    2
                )->default(0);

                $table->decimal(
                    'balance',
                    15,
                    2
                )->nullable();

                $table->char(
                    'currency',
                    3
                )->default('GBP');

                $table->char(
                    'fingerprint',
                    64
                )->unique();

                $table->string(
                    'status',
                    32
                )->default('unmatched');

                $table->string(
                    'matched_source_type',
                    64
                )->nullable();

                $table->unsignedBigInteger(
                    'matched_source_id'
                )->nullable();

                $table->foreignId(
                    'matched_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamp(
                    'matched_at'
                )->nullable();

                $table->foreignId(
                    'ignored_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamp(
                    'ignored_at'
                )->nullable();

                $table->text(
                    'notes'
                )->nullable();

                $table->json(
                    'raw_data'
                )->nullable();

                $table->timestamps();

                $table->index(
                    [
                        'status',
                        'transaction_date',
                    ],
                    'finance_bank_status_date_index'
                );

                $table->index(
                    [
                        'money_in',
                        'transaction_date',
                    ],
                    'finance_bank_credit_date_index'
                );

                $table->index(
                    [
                        'money_out',
                        'transaction_date',
                    ],
                    'finance_bank_debit_date_index'
                );

                $table->index(
                    [
                        'matched_source_type',
                        'matched_source_id',
                    ],
                    'finance_bank_match_source_index'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'finance_bank_transactions'
        );

        Schema::dropIfExists(
            'finance_bank_statement_imports'
        );
    }
};
