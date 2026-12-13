<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'passport_no')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->string('passport_no', 80)->nullable()->after('customer_city');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payments', 'passport_no')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->dropColumn('passport_no');
            });
        }
    }
};
