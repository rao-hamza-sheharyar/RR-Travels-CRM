<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_link_requests')) {
            return;
        }

        Schema::table('payment_link_requests', function (Blueprint $table): void {
            $this->string($table, 'installment_label');
            $this->unsignedSmallInteger($table, 'expiry_hours', 24);
            $this->decimal($table, 'gross_amount');
            $this->decimal($table, 'stripe_fee');
            $this->decimal($table, 'net_amount');
            $this->string($table, 'balance_transaction_id');
            $this->string($table, 'stripe_charge_id');
            $this->text($table, 'failure_reason');
            $this->string($table, 'decline_code', 80);
            $this->timestamp($table, 'cancelled_at');
            $this->text($table, 'cancellation_reason');
        });
    }

    public function down(): void
    {
        // Keep additive columns in place on rollback to avoid losing payment audit data.
    }

    private function string(Blueprint $table, string $column, int $length = 255): void
    {
        if (! Schema::hasColumn('payment_link_requests', $column)) {
            $table->string($column, $length)->nullable();
        }
    }

    private function text(Blueprint $table, string $column): void
    {
        if (! Schema::hasColumn('payment_link_requests', $column)) {
            $table->text($column)->nullable();
        }
    }

    private function timestamp(Blueprint $table, string $column): void
    {
        if (! Schema::hasColumn('payment_link_requests', $column)) {
            $table->timestamp($column)->nullable();
        }
    }

    private function decimal(Blueprint $table, string $column): void
    {
        if (! Schema::hasColumn('payment_link_requests', $column)) {
            $table->decimal($column, 10, 2)->nullable();
        }
    }

    private function unsignedSmallInteger(Blueprint $table, string $column, int $default): void
    {
        if (! Schema::hasColumn('payment_link_requests', $column)) {
            $table->unsignedSmallInteger($column)->default($default);
        }
    }
};
