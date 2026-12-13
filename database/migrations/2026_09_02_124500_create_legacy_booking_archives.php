<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_booking_archives', function (Blueprint $table) {
            $table->id();
            $table->string('source_key', 32);
            $table->string('source_label', 80);
            $table->unsignedBigInteger('legacy_booking_no');
            $table->string('booking_date_raw', 32)->nullable();
            $table->string('booking_status', 120)->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_email')->nullable();
            $table->string('customer_phone', 120)->nullable();
            $table->string('agent_name')->nullable();
            $table->string('brand')->nullable();
            $table->string('supplier')->nullable();
            $table->string('pnr')->nullable();
            $table->string('departure_airport')->nullable();
            $table->string('destination_airport')->nullable();
            $table->string('departure_date_raw', 32)->nullable();
            $table->string('return_date_raw', 32)->nullable();
            $table->decimal('derived_passenger_total', 14, 2)->default(0);
            $table->json('archive_json');
            $table->string('import_batch', 80);
            $table->string('source_file_sha256', 64);
            $table->timestamps();

            $table->unique(
                ['source_key', 'legacy_booking_no'],
                'legacy_booking_source_no_uq'
            );
            $table->index(['source_key', 'legacy_booking_no']);
            $table->index(['source_key', 'booking_status']);
            $table->index(['source_key', 'customer_name']);
            $table->index(['source_key', 'booking_date_raw']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_booking_archives');
    }
};
