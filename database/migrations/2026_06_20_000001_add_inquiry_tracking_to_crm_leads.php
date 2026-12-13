<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->string('normalized_phone', 32)->nullable()->index();
            $table->foreignId('customer_id')->nullable()->constrained('crm_customers')->nullOnDelete();
            $table->foreignId('whatsapp_conversation_id')->nullable()->constrained('whatsapp_conversations')->nullOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->string('source_record_id')->nullable();
            $table->string('inquiry_status', 32)->default('new')->index();
            $table->string('interest')->nullable();
            $table->text('first_message')->nullable();
            $table->text('latest_message')->nullable();
            $table->foreignId('assigned_agent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('first_inquiry_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('last_handled_at')->nullable();
            $table->unique(['source', 'source_record_id'], 'crm_leads_source_record_unique');
        });

        DB::table('crm_leads')->orderBy('id')->eachById(function ($lead): void {
            $phone = preg_replace('/\D+/', '', (string) $lead->phone);
            DB::table('crm_leads')->where('id', $lead->id)->update([
                'normalized_phone' => $phone !== '' ? $phone : null,
                'first_inquiry_at' => $lead->created_at,
                'last_message_at' => $lead->updated_at,
            ]);
        });

        Schema::table('bookings', function (Blueprint $table): void {
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('lead_id');
        });

        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->dropUnique('crm_leads_source_record_unique');
            $table->dropConstrainedForeignId('handled_by');
            $table->dropConstrainedForeignId('assigned_agent_id');
            $table->dropConstrainedForeignId('booking_id');
            $table->dropConstrainedForeignId('whatsapp_conversation_id');
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn([
                'normalized_phone', 'source_record_id', 'inquiry_status', 'interest',
                'first_message', 'latest_message', 'first_inquiry_at', 'last_message_at',
                'first_response_at', 'last_handled_at',
            ]);
        });
    }
};
