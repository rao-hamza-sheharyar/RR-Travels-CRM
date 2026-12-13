<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('airline_quotes', function (Blueprint $table): void {
            if (! Schema::hasColumn('airline_quotes', 'availability')) {
                $table->string('availability')->default('Available')->after('price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('airline_quotes', function (Blueprint $table): void {
            if (Schema::hasColumn('airline_quotes', 'availability')) {
                $table->dropColumn('availability');
            }
        });
    }
};
