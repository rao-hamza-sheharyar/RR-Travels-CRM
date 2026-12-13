<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'finance_bank_transactions',
            function (Blueprint $table): void {
                $table->unique(
                    [
                        'matched_source_type',
                        'matched_source_id',
                    ],
                    'finance_bank_match_source_unique'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'finance_bank_transactions',
            function (Blueprint $table): void {
                $table->dropUnique(
                    'finance_bank_match_source_unique'
                );
            }
        );
    }
};
