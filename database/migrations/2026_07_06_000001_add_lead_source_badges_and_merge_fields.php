<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (! Schema::hasColumn('crm_leads', 'source_badges')) {
                $table->json('source_badges')->nullable()->after('source');
            }
            if (! Schema::hasColumn('crm_leads', 'merged_into_lead_id')) {
                $table->unsignedBigInteger('merged_into_lead_id')->nullable()->index()->after('source_badges');
            }
            if (! Schema::hasColumn('crm_leads', 'merged_at')) {
                $table->timestamp('merged_at')->nullable()->after('merged_into_lead_id');
            }
            if (! Schema::hasColumn('crm_leads', 'merge_note')) {
                $table->text('merge_note')->nullable()->after('merged_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (Schema::hasColumn('crm_leads', 'merge_note')) {
                $table->dropColumn('merge_note');
            }
            if (Schema::hasColumn('crm_leads', 'merged_at')) {
                $table->dropColumn('merged_at');
            }
            if (Schema::hasColumn('crm_leads', 'merged_into_lead_id')) {
                $table->dropColumn('merged_into_lead_id');
            }
            if (Schema::hasColumn('crm_leads', 'source_badges')) {
                $table->dropColumn('source_badges');
            }
        });
    }
};
