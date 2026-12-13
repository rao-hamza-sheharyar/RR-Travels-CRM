<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_supplier_payables', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('service_type', 40);
            $table->decimal('payable_amount', 14, 2);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(
                ['booking_id', 'supplier_id', 'service_type'],
                'bsp_booking_supplier_service_unique'
            );

            $table->index('booking_id', 'bsp_booking_index');
            $table->index('supplier_id', 'bsp_supplier_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_supplier_payables');
    }
};
