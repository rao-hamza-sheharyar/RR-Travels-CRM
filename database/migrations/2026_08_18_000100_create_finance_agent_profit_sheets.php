<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_agent_profit_sheets', function (Blueprint $table): void {
            $table->id();
            $table->string('sheet_no', 40)->unique();
            $table->date('report_month')->index();
            $table->string('agent_key', 100)->index();
            $table->unsignedBigInteger('agent_user_id')->nullable()->index();
            $table->string('agent_name', 190);
            $table->string('status', 24)->default('draft')->index();
            $table->unsignedInteger('booking_count')->default(0);
            $table->unsignedInteger('included_count')->default(0);
            $table->unsignedInteger('excluded_count')->default(0);
            $table->unsignedInteger('incomplete_count')->default(0);
            $table->decimal('sales_total', 15, 2)->default(0);
            $table->decimal('paid_total', 15, 2)->default(0);
            $table->decimal('balance_total', 15, 2)->default(0);
            $table->decimal('cost_total', 15, 2)->default(0);
            $table->decimal('additional_cost_total', 15, 2)->default(0);
            $table->decimal('gross_profit_total', 15, 2)->default(0);
            $table->char('currency', 3)->default('GBP');
            $table->string('source_checksum', 64);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->unsignedBigInteger('submitted_by')->nullable()->index();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable()->index();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable()->index();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->unique(
                ['report_month', 'agent_key'],
                'agent_profit_month_agent_unique'
            );
        });

        Schema::create('finance_agent_profit_sheet_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('sheet_id')->index();
            $table->unsignedBigInteger('booking_id')->index();
            $table->timestamp('booking_updated_at')->nullable();
            $table->string('booking_no', 80);
            $table->date('booking_date');
            $table->string('agent_name', 190);
            $table->text('services')->nullable();
            $table->string('booking_status', 80)->nullable();
            $table->boolean('included')->default(true)->index();
            $table->string('exclusion_reason', 190)->nullable();
            $table->decimal('sale_amount', 15, 2)->default(0);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->decimal('balance_amount', 15, 2)->default(0);
            $table->decimal('cost_of_sale', 15, 2)->default(0);
            $table->decimal('additional_costs', 15, 2)->default(0);
            $table->decimal('gross_profit', 15, 2)->nullable();
            $table->string('cost_source', 80)->nullable();
            $table->boolean('cost_complete')->default(false)->index();
            $table->string('cost_issue', 190)->nullable();
            $table->timestamps();

            $table->unique(
                ['sheet_id', 'booking_id'],
                'agent_profit_sheet_booking_unique'
            );

            $table->foreign('sheet_id')
                ->references('id')
                ->on('finance_agent_profit_sheets')
                ->cascadeOnDelete();
        });

        Schema::create('finance_agent_profit_sheet_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('sheet_id')->index();
            $table->string('event_type', 40);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->text('message')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('sheet_id')
                ->references('id')
                ->on('finance_agent_profit_sheets')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_agent_profit_sheet_events');
        Schema::dropIfExists('finance_agent_profit_sheet_lines');
        Schema::dropIfExists('finance_agent_profit_sheets');
    }
};
