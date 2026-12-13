<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tawaf_enquiries', function (Blueprint $table) {
            $table->id();

            $table->string('reference', 100)->unique();
            $table->string('source', 40);
            $table->string('enquiry_type', 30);

            $table->string('name', 120);
            $table->string('phone', 30);
            $table->string('email', 160)->nullable();

            $table->string('destination', 160)->nullable();
            $table->json('details')->nullable();

            $table->string('status', 30)->default('new');

            $table->dateTime('consent_at');
            $table->dateTime('received_at');

            $table->string('payload_hash', 64);

            $table->string('sheet_sync_status', 30)
                ->default('pending');

            $table->unsignedInteger('sheet_sync_attempts')
                ->default(0);

            $table->dateTime('sheet_synced_at')->nullable();
            $table->dateTime('sheet_next_attempt_at')->nullable();

            $table->timestamps();

            $table->index(['source', 'received_at']);
            $table->index(['status', 'received_at']);
            $table->index([
                'sheet_sync_status',
                'sheet_next_attempt_at'
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tawaf_enquiries');
    }
};
