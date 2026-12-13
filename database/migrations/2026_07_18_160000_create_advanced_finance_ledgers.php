<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_suppliers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160)->unique();
            $table->string('email')->nullable();
            $table->string('phone', 80)->nullable();
            $table->string('account_reference', 160)->nullable()->index();
            $table->decimal('opening_balance', 14, 2)->default(0);
            $table->string('currency', 3)->default('GBP');
            $table->string('status', 20)->default('active')->index();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('updated_by')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('finance_supplier_transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->index();
            $table->unsignedBigInteger('booking_id')->nullable()->index();
            $table->string('entry_type', 24)->default('payment')->index();
            $table->decimal('amount', 14, 2);
            $table->date('transaction_date')->index();
            $table->string('payment_method', 80)->nullable()->index();
            $table->string('reference', 160)->nullable()->index();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('approved_by')->nullable()->index();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable()->index();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->index(['supplier_id', 'status', 'transaction_date'], 'finance_supplier_tx_supplier_status_date');
        });

        Schema::create('finance_expenses', function (Blueprint $table): void {
            $table->id();
            $table->date('expense_date')->index();
            $table->string('category', 100)->index();
            $table->string('description', 255);
            $table->decimal('amount', 14, 2);
            $table->string('payment_method', 80)->nullable()->index();
            $table->string('reference', 160)->nullable()->index();
            $table->unsignedBigInteger('booking_id')->nullable()->index();
            $table->unsignedBigInteger('supplier_id')->nullable()->index();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('approved_by')->nullable()->index();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable()->index();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'expense_date'], 'finance_expenses_status_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_expenses');
        Schema::dropIfExists('finance_supplier_transactions');
        Schema::dropIfExists('finance_suppliers');
    }
};
