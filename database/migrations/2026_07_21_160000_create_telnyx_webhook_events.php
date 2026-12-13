<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telnyx_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 120)->unique();
            $table->string('event_type', 120)->index();
            $table->string('channel', 40)->index();
            $table->string('provider_id', 160)->nullable()->index();
            $table->string('direction', 40)->nullable()->index();
            $table->string('status', 80)->default('received')->index();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->unsignedBigInteger('activity_id')->nullable()->index();
            $table->json('payload');
            $table->text('processing_error')->nullable();
            $table->timestamp('occurred_at')->nullable()->index();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telnyx_webhook_events');
    }
};
