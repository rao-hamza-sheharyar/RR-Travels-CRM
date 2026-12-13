<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table
                ->unsignedBigInteger('created_by_user_id')
                ->nullable()
                ->index();

            $table
                ->string('created_by_name', 190)
                ->nullable();

            $table
                ->string('created_by_role', 80)
                ->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropIndex(['created_by_user_id']);

            $table->dropColumn([
                'created_by_user_id',
                'created_by_name',
                'created_by_role',
            ]);
        });
    }
};
