<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commissions', function (Blueprint $table): void {
            $table->id();
            $table->string('agent_name');
            $table->string('booking_no')->nullable();
            $table->unsignedInteger('agent_commission')->default(0);
            $table->unsignedInteger('booking_commission')->default(0);
            $table->unsignedInteger('monthly_earnings')->default(0);
            $table->unsignedInteger('incentives')->default(0);
            $table->string('commission_month');
            $table->string('status')->default('Pending');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commissions');
    }
};
