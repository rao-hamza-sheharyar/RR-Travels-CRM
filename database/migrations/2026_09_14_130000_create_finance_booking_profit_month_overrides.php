<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'finance_booking_profit_month_overrides',
            function (Blueprint $table): void {
                $table->id();

                $table
                    ->unsignedBigInteger('booking_id')
                    ->unique();

                $table
                    ->date('reporting_month')
                    ->index();

                $table->date('original_issue_date');
                $table->char('original_issue_month', 7);
                $table->text('reason');

                $table
                    ->boolean('is_active')
                    ->default(true)
                    ->index();

                $table
                    ->unsignedBigInteger('created_by')
                    ->nullable();

                $table
                    ->unsignedBigInteger('updated_by')
                    ->nullable();

                $table
                    ->unsignedBigInteger('cleared_by')
                    ->nullable();

                $table
                    ->timestamp('cleared_at')
                    ->nullable();

                $table->timestamps();
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'finance_booking_profit_month_overrides'
        );
    }
};
