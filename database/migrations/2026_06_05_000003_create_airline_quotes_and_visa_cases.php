<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('airline_quotes', function (Blueprint $table): void {
            $table->id();
            $table->string('airline');
            $table->string('route');
            $table->unsignedInteger('price')->default(0);
            $table->date('quote_date');
            $table->timestamps();
        });

        Schema::create('visa_cases', function (Blueprint $table): void {
            $table->id();
            $table->string('customer_name')->nullable();
            $table->text('documents')->nullable();
            $table->string('status')->default('Documents Pending');
            $table->date('interview_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visa_cases');
        Schema::dropIfExists('airline_quotes');
    }
};
