<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_workflow_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('booking_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('event_type', 60)->index();
            $table->text('message');
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(
                ['booking_id', 'created_at'],
                'booking_workflow_booking_created_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_workflow_events');
    }
};
