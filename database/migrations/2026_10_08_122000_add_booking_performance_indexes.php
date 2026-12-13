<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'bookings',
            function (Blueprint $table): void {
                $table->index(
                    'updated_at',
                    'bookings_updated_at_perf_v1'
                );

                $table->index(
                    'booking_date',
                    'bookings_booking_date_perf_v1'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'bookings',
            function (Blueprint $table): void {
                $table->dropIndex(
                    'bookings_updated_at_perf_v1'
                );

                $table->dropIndex(
                    'bookings_booking_date_perf_v1'
                );
            }
        );
    }
};
