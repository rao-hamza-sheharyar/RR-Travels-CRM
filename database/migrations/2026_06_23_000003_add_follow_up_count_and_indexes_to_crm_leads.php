<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (! Schema::hasColumn('crm_leads', 'follow_up_count')) {
                $table->unsignedInteger('follow_up_count')->default(0)->after('follow_up_due_at');
            }

            $table->index('assigned_agent_id', 'crm_leads_assigned_agent_followup_idx');
            $table->index('last_agent_message_at', 'crm_leads_last_agent_message_idx');
            $table->index('last_customer_message_at', 'crm_leads_last_customer_message_idx');
        });
    }

    public function down(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->dropIndex('crm_leads_last_customer_message_idx');
            $table->dropIndex('crm_leads_last_agent_message_idx');
            $table->dropIndex('crm_leads_assigned_agent_followup_idx');
            if (Schema::hasColumn('crm_leads', 'follow_up_count')) {
                $table->dropColumn('follow_up_count');
            }
        });
    }
};
