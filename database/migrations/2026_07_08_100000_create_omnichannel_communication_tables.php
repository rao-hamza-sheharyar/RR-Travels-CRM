<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_communication_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lead_id')->constrained('crm_leads')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('crm_customers')->nullOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->string('channel', 24)->index();
            $table->string('direction', 16)->index();
            $table->string('provider', 32)->index();
            $table->string('provider_sid', 128)->nullable();
            $table->string('external_event_id', 160)->nullable();
            $table->string('status', 40)->index();
            $table->string('subject')->nullable();
            $table->string('recipient')->nullable();
            $table->string('sender')->nullable();
            $table->text('body_preview')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(['lead_id', 'occurred_at'], 'lead_comm_lead_time_idx');
            $table->index(['agent_id', 'occurred_at'], 'lead_comm_agent_time_idx');
            $table->index(['channel', 'status', 'occurred_at'], 'lead_comm_channel_status_time_idx');
            $table->unique(['provider', 'provider_sid', 'external_event_id'], 'lead_comm_provider_event_unique');
        });

        Schema::create('twilio_message_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_id')->nullable()->constrained('lead_communication_activities')->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->string('message_sid', 128)->nullable();
            $table->string('event_id', 160)->nullable();
            $table->string('channel', 24)->index();
            $table->string('direction', 16)->nullable();
            $table->string('status', 40)->index();
            $table->string('from_number')->nullable();
            $table->string('to_number')->nullable();
            $table->text('body_preview')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->unique(['message_sid', 'event_id'], 'twilio_msg_event_unique');
            $table->index(['lead_id', 'occurred_at'], 'twilio_msg_lead_time_idx');
        });

        Schema::create('twilio_call_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_id')->nullable()->constrained('lead_communication_activities')->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->string('call_sid', 128)->nullable();
            $table->string('event_id', 160)->nullable();
            $table->string('direction', 16)->nullable();
            $table->string('status', 40)->index();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->string('from_number')->nullable();
            $table->string('to_number')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->unique(['call_sid', 'event_id'], 'twilio_call_event_unique');
            $table->index(['lead_id', 'occurred_at'], 'twilio_call_lead_time_idx');
        });

        Schema::create('sendgrid_email_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_id')->nullable()->constrained('lead_communication_activities')->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->string('message_id', 160)->nullable();
            $table->string('event_id', 160)->nullable();
            $table->string('event_type', 40)->index();
            $table->string('email')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->unique(['message_id', 'event_id'], 'sendgrid_email_event_unique');
            $table->index(['lead_id', 'occurred_at'], 'sendgrid_email_lead_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sendgrid_email_events');
        Schema::dropIfExists('twilio_call_events');
        Schema::dropIfExists('twilio_message_events');
        Schema::dropIfExists('lead_communication_activities');
    }
};
