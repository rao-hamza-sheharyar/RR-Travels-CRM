<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            Schema::hasTable('bookings')
            && ! Schema::hasColumn(
                'bookings',
                'visa_supplier_payable'
            )
        ) {
            Schema::table(
                'bookings',
                function (Blueprint $table): void {
                    $table
                        ->decimal(
                            'visa_supplier_payable',
                            12,
                            2
                        )
                        ->nullable()
                        ->after('visa_total_amount');
                }
            );
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('bookings')
            && Schema::hasColumn(
                'bookings',
                'visa_supplier_payable'
            )
        ) {
            Schema::table(
                'bookings',
                function (Blueprint $table): void {
                    $table->dropColumn(
                        'visa_supplier_payable'
                    );
                }
            );
        }
    }
};
