<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_messages', 'sent_by_name')) {
                $table->string('sent_by_name')->nullable()->after('created_by');
            }

            if (! Schema::hasColumn('whatsapp_messages', 'customer_number')) {
                $table->string('customer_number')->nullable()->after('sent_by_name');
            }

            if (! Schema::hasColumn('whatsapp_messages', 'media_url')) {
                $table->string('media_url')->nullable()->after('customer_number');
            }

            if (! Schema::hasColumn('whatsapp_messages', 'template_name')) {
                $table->string('template_name')->nullable()->after('media_url');
            }
        });

        Schema::create('whatsapp_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 80);
            $table->string('whatsapp_message_id')->nullable();
            $table->foreignId('conversation_id')->nullable()->constrained('whatsapp_conversations')->nullOnDelete();
            $table->string('status')->nullable();
            $table->json('payload');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['event_type', 'created_at'], 'wa_webhook_events_type_created_idx');
            $table->index('whatsapp_message_id', 'wa_webhook_events_message_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_webhook_events');

        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            foreach (['template_name', 'media_url', 'customer_number', 'sent_by_name'] as $column) {
                if (Schema::hasColumn('whatsapp_messages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
