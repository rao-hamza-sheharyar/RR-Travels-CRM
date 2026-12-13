<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('booking_passengers')) {
            Schema::create('booking_passengers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
                $table->string('title', 40)->nullable();
                $table->string('first_name', 120)->nullable();
                $table->string('middle_name', 120)->nullable();
                $table->string('surname', 120)->nullable();
                $table->date('dob')->nullable();
                $table->string('passenger_type', 40)->nullable();
                $table->decimal('flight_amount', 12, 2)->default(0);
                $table->decimal('hotel_amount', 12, 2)->default(0);
                $table->decimal('cab_amount', 12, 2)->default(0);
                $table->decimal('fee_amount', 12, 2)->default(0);
                $table->decimal('total_amount', 12, 2)->default(0);
                $table->text('details')->nullable();
                $table->timestamps();
            });
        }

        Schema::table('bookings', function (Blueprint $table): void {
            if (! Schema::hasColumn('bookings', 'deleted_at')) {
                $table->timestamp('deleted_at')->nullable()->index()->after('updated_at');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_passengers');

        Schema::table('bookings', function (Blueprint $table): void {
            if (Schema::hasColumn('bookings', 'deleted_at')) {
                $table->dropColumn('deleted_at');
            }
        });
    }
};
