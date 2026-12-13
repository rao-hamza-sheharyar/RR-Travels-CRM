<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telnyx_call_ring_legs', function (Blueprint $table): void {
            $table->id();
            $table->string('session_uuid', 36)->index();
            $table->unsignedBigInteger('agent_endpoint_id')->index();
            $table->unsignedBigInteger('agent_id')->index();
            $table->unsignedBigInteger('transfer_id')->nullable()->index();
            $table->string('kind', 20)->default('inbound')->index();
            $table->string('status', 30)->default('queued')->index();
            $table->string('call_control_id', 255)->nullable()->unique();
            $table->string('call_session_id', 100)->nullable()->index();
            $table->timestamp('ringing_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('telnyx_call_transfers', function (Blueprint $table): void {
            $table->id();
            $table->string('session_uuid', 36)->index();
            $table->unsignedBigInteger('from_agent_id')->index();
            $table->unsignedBigInteger('to_agent_id')->index();
            $table->unsignedBigInteger('to_endpoint_id')->nullable()->index();
            $table->string('status', 30)->default('requested')->index();
            $table->string('source_call_control_id', 255)->nullable();
            $table->string('target_call_control_id', 255)->nullable()->unique();
            $table->string('requested_by_ip', 64)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telnyx_call_transfers');
        Schema::dropIfExists('telnyx_call_ring_legs');
    }
};
