<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('booking_payment_rows')) {
            return;
        }

        Schema::create('booking_payment_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->string('method', 40);
            $table->decimal('amount', 12, 2);
            $table->date('payment_date');
            $table->string('reference_note', 255)->nullable();
            $table->string('card_holder_name', 120)->nullable();
            $table->string('card_last4', 4)->nullable();
            $table->unsignedTinyInteger('card_expiry_month')->nullable();
            $table->unsignedSmallInteger('card_expiry_year')->nullable();
            $table->string('payment_reference', 255)->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'payment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_payment_rows');
    }
};
