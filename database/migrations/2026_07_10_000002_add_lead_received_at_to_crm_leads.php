<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('crm_leads', 'lead_received_at')) {
            Schema::table('crm_leads', function (Blueprint $table): void {
                $table->timestamp('lead_received_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('crm_leads', 'lead_received_at')) {
            Schema::table('crm_leads', function (Blueprint $table): void {
                $table->dropColumn('lead_received_at');
            });
        }
    }
};
