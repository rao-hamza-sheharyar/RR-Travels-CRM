<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->index('stage', 'crm_leads_stage_idx');
            $table->index('owner', 'crm_leads_owner_idx');
            $table->index('phone', 'crm_leads_phone_idx');
        });

        Schema::table('crm_customers', function (Blueprint $table): void {
            $table->index('phone', 'crm_customers_phone_idx');
            $table->index('email', 'crm_customers_email_idx');
        });

        Schema::table('bookings', function (Blueprint $table): void {
            $table->index('customer_name', 'bookings_customer_name_idx');
            $table->index('status', 'bookings_status_idx');
            $table->index('departure_date', 'bookings_departure_date_idx');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->index('customer_name', 'payments_customer_name_idx');
            $table->index('status', 'payments_status_idx');
            $table->index('payment_date', 'payments_payment_date_idx');
        });

        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            $table->index('assigned_to', 'wa_conversations_assigned_to_idx');
            $table->index('status', 'wa_conversations_status_idx');
            $table->index('phone', 'wa_conversations_phone_idx');
        });

        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            $table->index(['conversation_id', 'created_at'], 'wa_messages_conversation_created_idx');
            $table->index('direction', 'wa_messages_direction_idx');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            $table->dropIndex('wa_messages_direction_idx');
            $table->dropIndex('wa_messages_conversation_created_idx');
        });

        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            $table->dropIndex('wa_conversations_phone_idx');
            $table->dropIndex('wa_conversations_status_idx');
            $table->dropIndex('wa_conversations_assigned_to_idx');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_payment_date_idx');
            $table->dropIndex('payments_status_idx');
            $table->dropIndex('payments_customer_name_idx');
        });

        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropIndex('bookings_departure_date_idx');
            $table->dropIndex('bookings_status_idx');
            $table->dropIndex('bookings_customer_name_idx');
        });

        Schema::table('crm_customers', function (Blueprint $table): void {
            $table->dropIndex('crm_customers_email_idx');
            $table->dropIndex('crm_customers_phone_idx');
        });

        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->dropIndex('crm_leads_phone_idx');
            $table->dropIndex('crm_leads_owner_idx');
            $table->dropIndex('crm_leads_stage_idx');
        });
    }
};
