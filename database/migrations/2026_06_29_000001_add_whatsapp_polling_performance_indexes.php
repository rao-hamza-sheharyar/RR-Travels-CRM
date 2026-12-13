<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addIndexIfPossible('whatsapp_conversations', ['last_message_at', 'updated_at', 'id'], 'wa_conv_last_updated_id_idx');
        $this->addIndexIfPossible('whatsapp_conversations', ['lead_id', 'assigned_to'], 'wa_conv_lead_assigned_idx');

        $this->addIndexIfPossible('whatsapp_messages', ['conversation_id', 'id'], 'wa_messages_conversation_id_idx');
        $this->addIndexIfPossible('whatsapp_messages', ['conversation_id', 'direction', 'created_at'], 'wa_messages_conv_dir_created_idx');

        if (Schema::hasColumn('whatsapp_messages', 'whatsapp_timestamp')) {
            $this->addIndexIfPossible('whatsapp_messages', ['conversation_id', 'whatsapp_timestamp', 'id'], 'wa_messages_conv_wa_ts_id_idx');
        }
    }

    public function down(): void
    {
        $this->dropIndexIfPossible('whatsapp_messages', 'wa_messages_conv_wa_ts_id_idx');
        $this->dropIndexIfPossible('whatsapp_messages', 'wa_messages_conv_dir_created_idx');
        $this->dropIndexIfPossible('whatsapp_messages', 'wa_messages_conversation_id_idx');

        $this->dropIndexIfPossible('whatsapp_conversations', 'wa_conv_lead_assigned_idx');
        $this->dropIndexIfPossible('whatsapp_conversations', 'wa_conv_last_updated_id_idx');
    }

    private function addIndexIfPossible(string $tableName, array $columns, string $indexName): void
    {
        try {
            if (! Schema::hasTable($tableName)) {
                return;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($tableName, $column)) {
                    return;
                }
            }

            Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName): void {
                $table->index($columns, $indexName);
            });
        } catch (Throwable) {
            // Older installs may already have equivalent indexes. Keep this migration idempotent.
        }
    }

    private function dropIndexIfPossible(string $tableName, string $indexName): void
    {
        try {
            if (! Schema::hasTable($tableName)) {
                return;
            }

            Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
                $table->dropIndex($indexName);
            });
        } catch (Throwable) {
            //
        }
    }
};
