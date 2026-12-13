<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            ! Schema::hasColumn(
                'bookings',
                'client_ticket_number'
            )
        ) {
            Schema::table(
                'bookings',
                function (Blueprint $table): void {
                    $table
                        ->string(
                            'client_ticket_number',
                            500
                        )
                        ->nullable()
                        ->after('pnr');
                }
            );
        }
    }

    public function down(): void
    {
        if (
            Schema::hasColumn(
                'bookings',
                'client_ticket_number'
            )
        ) {
            Schema::table(
                'bookings',
                function (Blueprint $table): void {
                    $table->dropColumn(
                        'client_ticket_number'
                    );
                }
            );
        }
    }
};
