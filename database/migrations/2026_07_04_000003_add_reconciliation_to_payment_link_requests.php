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
            $this->string($table, 'reconciliation_status', 40);
            $this->text($table, 'invoice_pdf_path');
            $this->timestamp($table, 'invoice_generated_at');
            $this->text($table, 'reconciliation_error');
            $this->string($table, 'tax_label', 120);
            $this->decimal($table, 'tax_amount');
            $this->decimal($table, 'tax_rate');
        });
    }

    public function down(): void
    {
        // Keep additive finance reconciliation columns to preserve audit history.
    }

    private function string(Blueprint $table, string $column, int $length = 255): void
    {
        if (! Schema::hasColumn('payment_link_requests', $column)) {
            $table->string($column, $length)->nullable()->index();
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
};
