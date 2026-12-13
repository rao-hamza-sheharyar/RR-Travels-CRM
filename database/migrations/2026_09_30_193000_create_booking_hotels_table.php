<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('booking_hotels')) {
            return;
        }

        Schema::create('booking_hotels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')
                ->constrained('bookings')
                ->cascadeOnDelete();

            $table->unsignedInteger('sort_order')->default(1);

            $table->string('hotel_name', 180);
            $table->string('hotel_country', 120);
            $table->string('hotel_city', 120);
            $table->date('hotel_check_in_date');
            $table->date('hotel_check_out_date');
            $table->unsignedInteger('hotel_nights')->nullable();
            $table->unsignedInteger('hotel_rooms')->default(1);
            $table->string('hotel_room_type', 120);
            $table->string('hotel_meal_plan', 120)->nullable();
            $table->string('hotel_guest_type', 120)->nullable();

            $table->string('lead_guest_name', 160)->nullable();
            $table->string('lead_guest_email', 180)->nullable();
            $table->string('lead_guest_mobile', 80)->nullable();

            $table->string('hotel_supplier', 180)->nullable();
            $table->string('hotel_supplier_agent', 160)->nullable();
            $table->string('hotel_supplier_reference', 160)->nullable();
            $table->string('hotel_confirmation_no', 160)->nullable();
            $table->string('hotel_voucher_no', 160)->nullable();

            $table->decimal('hotel_room_charges', 12, 2)->default(0);
            $table->decimal('hotel_tax', 12, 2)->default(0);
            $table->decimal('hotel_service_charge', 12, 2)->default(0);
            $table->decimal('hotel_other_charges', 12, 2)->default(0);
            $table->decimal('hotel_total_amount', 12, 2)->default(0);

            $table->timestamps();

            $table->index(['booking_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_hotels');
    }
};
