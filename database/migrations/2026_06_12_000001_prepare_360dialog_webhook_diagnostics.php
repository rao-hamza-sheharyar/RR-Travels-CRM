<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_webhook_events', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_webhook_events', 'provider')) {
                $table->string('provider', 40)->default('meta_direct')->after('id');
            }

            if (! Schema::hasColumn('whatsapp_webhook_events', 'raw_event_type')) {
                $table->string('raw_event_type', 120)->nullable()->after('event_type');
            }

            if (! Schema::hasColumn('whatsapp_webhook_events', 'processing_error')) {
                $table->text('processing_error')->nullable()->after('payload');
            }

            $table->index(['provider', 'event_type', 'created_at'], 'wa_webhook_provider_event_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_webhook_events', function (Blueprint $table): void {
            $table->dropIndex('wa_webhook_provider_event_created_idx');

            foreach (['processing_error', 'raw_event_type', 'provider'] as $column) {
                if (Schema::hasColumn('whatsapp_webhook_events', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
