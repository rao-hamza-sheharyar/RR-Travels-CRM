<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telnyx_call_recordings', function (Blueprint $table): void {
            $table->id();
            $table->string('recording_id', 100)->nullable()->unique();
            $table->string('call_control_id', 255)->unique();
            $table->string('call_leg_id', 100)->nullable()->index();
            $table->string('call_session_id', 100)->nullable()->index();
            $table->unsignedBigInteger('activity_id')->nullable()->index();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->unsignedBigInteger('agent_id')->nullable()->index();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->unsignedBigInteger('booking_id')->nullable()->index();
            $table->string('direction', 20)->nullable()->index();
            $table->string('status', 50)->default('requested')->index();
            $table->string('format', 10)->nullable();
            $table->string('channels', 20)->nullable();
            $table->string('recording_track', 20)->nullable();

            $table->boolean('staff_notice_acknowledged')->default(false);
            $table->unsignedBigInteger('staff_notice_acknowledged_by')->nullable()->index();
            $table->timestamp('staff_notice_acknowledged_at')->nullable();
            $table->string('notice_version', 80)->nullable();
            $table->string('notice_text_sha256', 64)->nullable();
            $table->timestamp('customer_notice_requested_at')->nullable();
            $table->timestamp('customer_notice_completed_at')->nullable();
            $table->timestamp('customer_opted_out_at')->nullable();
            $table->string('customer_opt_out_digit', 5)->nullable();

            $table->timestamp('recording_started_at')->nullable();
            $table->timestamp('recording_ended_at')->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamp('provider_deleted_at')->nullable();
            $table->timestamp('retention_until')->nullable()->index();
            $table->boolean('legal_hold')->default(false)->index();
            $table->text('legal_hold_reason')->nullable();
            $table->unsignedBigInteger('legal_hold_by')->nullable();
            $table->timestamp('legal_hold_at')->nullable();

            $table->string('storage_disk', 50)->nullable();
            $table->string('storage_path', 500)->nullable();
            $table->string('encryption_version', 40)->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->text('processing_error')->nullable();
            $table->timestamp('last_accessed_at')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->text('deletion_reason')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('telnyx_call_recording_audits', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('recording_row_id')->nullable()->index();
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->string('action', 80)->index();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->json('context')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telnyx_call_recording_audits');
        Schema::dropIfExists('telnyx_call_recordings');
    }
};
