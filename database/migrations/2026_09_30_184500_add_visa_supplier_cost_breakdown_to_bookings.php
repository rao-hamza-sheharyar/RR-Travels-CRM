<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bookings')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table): void {
            if (! Schema::hasColumn('bookings', 'visa_basic_cost')) {
                $table
                    ->decimal('visa_basic_cost', 12, 2)
                    ->nullable()
                    ->after('visa_supplier_payable');
            }

            if (! Schema::hasColumn('bookings', 'visa_tax_cost')) {
                $table
                    ->decimal('visa_tax_cost', 12, 2)
                    ->nullable()
                    ->after('visa_basic_cost');
            }

            if (! Schema::hasColumn('bookings', 'visa_apc_cost')) {
                $table
                    ->decimal('visa_apc_cost', 12, 2)
                    ->nullable()
                    ->after('visa_tax_cost');
            }

            if (! Schema::hasColumn('bookings', 'visa_safi_cost')) {
                $table
                    ->decimal('visa_safi_cost', 12, 2)
                    ->nullable()
                    ->after('visa_apc_cost');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('bookings')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table): void {
            foreach ([
                'visa_safi_cost',
                'visa_apc_cost',
                'visa_tax_cost',
                'visa_basic_cost',
            ] as $column) {
                if (Schema::hasColumn('bookings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
