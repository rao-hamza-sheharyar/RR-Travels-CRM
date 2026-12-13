<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telnyx_agent_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('endpoint_type', 20)->default('sip')->index();
            $table->string('sip_uri', 255)->nullable();
            $table->string('telephony_credential_id', 100)->nullable()->unique();
            $table->string('sip_username', 150)->nullable();
            $table->string('display_name', 150)->nullable();
            $table->unsignedInteger('priority')->default(100)->index();
            $table->boolean('active')->default(true)->index();
            $table->string('status', 30)->default('offline')->index();
            $table->string('current_session_uuid', 36)->nullable()->index();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('last_call_started_at')->nullable();
            $table->timestamp('last_call_ended_at')->nullable();
            $table->string('recording_policy_version', 80)->nullable();
            $table->timestamp('recording_policy_acknowledged_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('telnyx_call_sessions', function (Blueprint $table): void {
            $table->id();
            $table->string('session_uuid', 36)->unique();
            $table->string('direction', 20)->index();
            $table->string('status', 50)->default('created')->index();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->unsignedBigInteger('activity_id')->nullable()->index();
            $table->unsignedBigInteger('agent_id')->nullable()->index();
            $table->unsignedBigInteger('agent_endpoint_id')->nullable()->index();
            $table->string('customer_call_control_id', 255)->nullable()->unique();
            $table->string('agent_call_control_id', 255)->nullable()->unique();
            $table->string('provider_call_session_id', 100)->nullable()->index();
            $table->string('customer_phone', 32)->nullable()->index();
            $table->string('business_phone', 32)->nullable();
            $table->string('agent_destination', 255)->nullable();
            $table->string('agent_endpoint_type', 20)->nullable();
            $table->boolean('recording_requested')->default(false)->index();
            $table->boolean('staff_policy_acknowledged')->default(false);
            $table->boolean('customer_opted_out')->default(false);
            $table->timestamp('customer_notice_completed_at')->nullable();
            $table->timestamp('routing_started_at')->nullable();
            $table->timestamp('agent_answered_at')->nullable();
            $table->timestamp('customer_answered_at')->nullable();
            $table->timestamp('bridged_at')->nullable();
            $table->timestamp('ended_at')->nullable()->index();
            $table->text('failure_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telnyx_call_sessions');
        Schema::dropIfExists('telnyx_agent_endpoints');
    }
};
