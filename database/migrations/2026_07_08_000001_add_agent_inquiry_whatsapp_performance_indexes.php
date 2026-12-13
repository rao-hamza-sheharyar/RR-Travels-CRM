<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addIndex(
            'crm_leads',
            'crm_leads_agent_status_activity_idx',
            ['assigned_agent_id', 'inquiry_status', 'last_message_at', 'updated_at']
        );

        $this->addIndex(
            'crm_leads',
            'crm_leads_agent_phone_idx',
            ['assigned_agent_id', 'normalized_phone']
        );

        $this->addIndex(
            'crm_leads',
            'crm_leads_whatsapp_conversation_idx',
            ['whatsapp_conversation_id']
        );

        $this->addIndex(
            'whatsapp_conversations',
            'wa_conv_assigned_status_activity_idx',
            ['assigned_to', 'status', 'last_message_at', 'updated_at']
        );

        $this->addIndex(
            'whatsapp_conversations',
            'wa_conv_phone_activity_idx',
            ['phone', 'last_message_at']
        );

        $this->addIndex(
            'whatsapp_messages',
            'wa_msg_conv_id_created_idx',
            ['conversation_id', 'id', 'created_at']
        );
    }

    public function down(): void
    {
        foreach ([
            ['crm_leads', 'crm_leads_agent_status_activity_idx'],
            ['crm_leads', 'crm_leads_agent_phone_idx'],
            ['crm_leads', 'crm_leads_whatsapp_conversation_idx'],
            ['whatsapp_conversations', 'wa_conv_assigned_status_activity_idx'],
            ['whatsapp_conversations', 'wa_conv_phone_activity_idx'],
            ['whatsapp_messages', 'wa_msg_conv_id_created_idx'],
        ] as [$table, $index]) {
            if ($this->indexExists($table, $index)) {
                Schema::table($table, function (Blueprint $blueprint) use ($index) {
                    $blueprint->dropIndex($index);
                });
            }
        }
    }

    private function addIndex(string $table, string $index, array $columns): void
    {
        if (! Schema::hasTable($table) || $this->indexExists($table, $index)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return;
            }
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $index) {
            $blueprint->index($columns, $index);
        });
    }

    private function indexExists(string $table, string $index): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }

        return collect(Schema::getIndexes($table))
            ->contains(function (array $existing) use ($index): bool {
                return ($existing['name'] ?? null) === $index;
            });
    }
};