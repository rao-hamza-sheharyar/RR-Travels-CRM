<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_payment_rows', function (Blueprint $table): void {
            $table->foreignId('transaction_head_id')
                ->nullable()
                ->after('payment_reference')
                ->constrained('finance_transaction_heads')
                ->nullOnDelete();

            $table->uuid('bank_book_sync_key')
                ->nullable()
                ->unique()
                ->after('transaction_head_id');

            $table->foreignId('finance_journal_entry_id')
                ->nullable()
                ->after('bank_book_sync_key')
                ->constrained('finance_journal_entries')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('booking_payment_rows', function (Blueprint $table): void {
            $table->dropForeign(['finance_journal_entry_id']);
            $table->dropForeign(['transaction_head_id']);
            $table->dropUnique(['bank_book_sync_key']);

            $table->dropColumn([
                'finance_journal_entry_id',
                'bank_book_sync_key',
                'transaction_head_id',
            ]);
        });
    }
};
