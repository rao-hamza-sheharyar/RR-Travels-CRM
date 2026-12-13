<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_message_reactions')) {
            return;
        }

        Schema::create('whatsapp_message_reactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
            $table->string('target_whatsapp_message_id')->nullable();
            $table->string('customer_number')->nullable();
            $table->string('emoji', 32);
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'target_whatsapp_message_id', 'customer_number', 'emoji'], 'wa_reactions_dedupe_idx');
            $table->index(['conversation_id', 'created_at'], 'wa_reactions_conversation_created_idx');
            $table->index('target_whatsapp_message_id', 'wa_reactions_target_wamid_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_message_reactions');
    }
};
