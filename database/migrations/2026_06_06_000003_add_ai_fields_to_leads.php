<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (! Schema::hasColumn('crm_leads', 'passenger_count')) {
                $table->unsignedSmallInteger('passenger_count')->nullable()->after('travel_date');
            }

            if (! Schema::hasColumn('crm_leads', 'lead_score')) {
                $table->string('lead_score')->default('Medium')->after('passenger_count');
            }
        });
    }

    public function down(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (Schema::hasColumn('crm_leads', 'lead_score')) {
                $table->dropColumn('lead_score');
            }

            if (Schema::hasColumn('crm_leads', 'passenger_count')) {
                $table->dropColumn('passenger_count');
            }
        });
    }
};
