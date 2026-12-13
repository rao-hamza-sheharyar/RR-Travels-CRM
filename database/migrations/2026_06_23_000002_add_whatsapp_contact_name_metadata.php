<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['whatsapp_conversations', 'crm_leads', 'crm_customers'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $after = $tableName === 'whatsapp_conversations' ? 'customer_name' : 'name';

                if (! Schema::hasColumn($tableName, 'name_source')) {
                    $table->string('name_source', 40)->nullable()->after($after);
                }

                if (! Schema::hasColumn($tableName, 'name_synced_at')) {
                    $table->timestamp('name_synced_at')->nullable()->after('name_source');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['whatsapp_conversations', 'crm_leads', 'crm_customers'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (Schema::hasColumn($tableName, 'name_synced_at')) {
                    $table->dropColumn('name_synced_at');
                }

                if (Schema::hasColumn($tableName, 'name_source')) {
                    $table->dropColumn('name_source');
                }
            });
        }
    }
};
