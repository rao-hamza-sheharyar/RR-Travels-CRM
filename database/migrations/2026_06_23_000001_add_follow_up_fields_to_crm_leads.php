<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (! Schema::hasColumn('crm_leads', 'assigned_at')) $table->timestamp('assigned_at')->nullable()->after('assigned_agent_id');
            if (! Schema::hasColumn('crm_leads', 'assigned_by')) $table->foreignId('assigned_by')->nullable()->after('assigned_at')->constrained('users')->nullOnDelete();
            if (! Schema::hasColumn('crm_leads', 'follow_up_status')) $table->string('follow_up_status', 32)->nullable()->index()->after('last_handled_at');
            if (! Schema::hasColumn('crm_leads', 'follow_up_due_at')) $table->timestamp('follow_up_due_at')->nullable()->index()->after('follow_up_status');
            if (! Schema::hasColumn('crm_leads', 'last_agent_message_at')) $table->timestamp('last_agent_message_at')->nullable()->after('follow_up_due_at');
            if (! Schema::hasColumn('crm_leads', 'last_customer_message_at')) $table->timestamp('last_customer_message_at')->nullable()->after('last_agent_message_at');
            if (! Schema::hasColumn('crm_leads', 'last_note_at')) $table->timestamp('last_note_at')->nullable()->after('last_customer_message_at');
            if (! Schema::hasColumn('crm_leads', 'closed_at')) $table->timestamp('closed_at')->nullable()->after('last_note_at');
            if (! Schema::hasColumn('crm_leads', 'closed_by')) $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
            if (! Schema::hasColumn('crm_leads', 'close_reason')) $table->text('close_reason')->nullable()->after('closed_by');
            if (! Schema::hasColumn('crm_leads', 'close_status')) $table->string('close_status', 32)->nullable()->index()->after('close_reason');
        });
    }

    public function down(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (Schema::hasColumn('crm_leads', 'closed_by')) $table->dropConstrainedForeignId('closed_by');
            if (Schema::hasColumn('crm_leads', 'assigned_by')) $table->dropConstrainedForeignId('assigned_by');
            $table->dropColumn(array_values(array_filter([
                Schema::hasColumn('crm_leads', 'assigned_at') ? 'assigned_at' : null,
                Schema::hasColumn('crm_leads', 'follow_up_status') ? 'follow_up_status' : null,
                Schema::hasColumn('crm_leads', 'follow_up_due_at') ? 'follow_up_due_at' : null,
                Schema::hasColumn('crm_leads', 'last_agent_message_at') ? 'last_agent_message_at' : null,
                Schema::hasColumn('crm_leads', 'last_customer_message_at') ? 'last_customer_message_at' : null,
                Schema::hasColumn('crm_leads', 'last_note_at') ? 'last_note_at' : null,
                Schema::hasColumn('crm_leads', 'closed_at') ? 'closed_at' : null,
                Schema::hasColumn('crm_leads', 'close_reason') ? 'close_reason' : null,
                Schema::hasColumn('crm_leads', 'close_status') ? 'close_status' : null,
            ])));
        });
    }
};
