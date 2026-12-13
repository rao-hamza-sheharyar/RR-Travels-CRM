<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach (['bookings', 'payments'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'airline')) {
                continue;
            }

            DB::statement("ALTER TABLE `{$table}` MODIFY `airline` VARCHAR(191) NULL");
        }
    }

    public function down(): void
    {
        // Intentionally left blank. Narrowing this column could truncate valid airline names.
    }
};
