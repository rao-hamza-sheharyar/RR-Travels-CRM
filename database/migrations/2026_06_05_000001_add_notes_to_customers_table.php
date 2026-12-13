<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_customers', function (Blueprint $table): void {
            if (! Schema::hasColumn('crm_customers', 'notes')) {
                $table->text('notes')->nullable()->after('lifetime_value');
            }
        });
    }

    public function down(): void
    {
        Schema::table('crm_customers', function (Blueprint $table): void {
            $table->dropColumn('notes');
        });
    }
};
