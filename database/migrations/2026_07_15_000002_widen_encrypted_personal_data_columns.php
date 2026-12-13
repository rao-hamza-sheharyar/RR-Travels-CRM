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

        $columns = [
            'booking_passengers' => ['first_name', 'middle_name', 'surname', 'passport_no'],
            'bookings' => ['passenger_first_name', 'passenger_middle_name', 'passenger_surname', 'passenger_rows'],
            'crm_customers' => ['passport_no'],
            'payments' => ['passport_no', 'passenger_rows'],
        ];

        foreach ($columns as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($fields as $field) {
                if (Schema::hasColumn($table, $field)) {
                    DB::statement(sprintf('ALTER TABLE `%s` MODIFY `%s` TEXT NULL', $table, $field));
                }
            }
        }
    }

    public function down(): void
    {
        // Forward-only: shrinking encrypted columns could truncate ciphertext.
    }
};
