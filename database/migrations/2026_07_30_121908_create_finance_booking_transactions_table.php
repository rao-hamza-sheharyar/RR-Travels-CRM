<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'finance_booking_transactions',
            function (Blueprint $table): void {
                $table->id();

                $table
                    ->unsignedBigInteger('booking_id')
                    ->index();

                $table
                    ->string('entry_type', 32)
                    ->index();

                $table
                    ->string('direction', 10)
                    ->index();

                $table->decimal('amount', 14, 2);

                $table
                    ->date('transaction_date')
                    ->index();

                $table
                    ->string('payment_method', 80)
                    ->nullable()
                    ->index();

                $table
                    ->string('reference', 160)
                    ->nullable();

                $table->string('description', 255);

                $table->text('notes')->nullable();

                $table
                    ->char('currency', 3)
                    ->default('GBP');

                $table
                    ->string('status', 20)
                    ->default('pending')
                    ->index();

                $table
                    ->unsignedBigInteger('created_by')
                    ->nullable()
                    ->index();

                $table
                    ->unsignedBigInteger('approved_by')
                    ->nullable()
                    ->index();

                $table
                    ->timestamp('approved_at')
                    ->nullable();

                $table
                    ->unsignedBigInteger('voided_by')
                    ->nullable()
                    ->index();

                $table
                    ->timestamp('voided_at')
                    ->nullable();

                $table
                    ->text('void_reason')
                    ->nullable();

                $table->timestamps();

                $table->index(
                    [
                        'booking_id',
                        'status',
                        'transaction_date',
                    ],
                    'finance_booking_tx_booking_status_date'
                );

                $table->unique(
                    [
                        'booking_id',
                        'reference',
                    ],
                    'finance_booking_tx_booking_reference_unique'
                );

                $table
                    ->foreign('booking_id')
                    ->references('id')
                    ->on('bookings')
                    ->restrictOnDelete();
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'finance_booking_transactions'
        );
    }
};
