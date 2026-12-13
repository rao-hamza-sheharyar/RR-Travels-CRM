<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('connection_type')->default('business_app_coexistence');
            $table->string('status')->default('pending');
            $table->boolean('is_active')->default(false);
            $table->unsignedTinyInteger('active_slot')->nullable();
            $table->string('waba_id')->nullable();
            $table->string('phone_number_id')->nullable();
            $table->string('business_id')->nullable();
            $table->string('phone')->nullable();
            $table->string('platform_type')->nullable();
            $table->string('phone_status')->nullable();
            $table->string('name_status')->nullable();
            $table->string('quality_rating')->nullable();
            $table->boolean('coexistence_enabled')->default(false);
            $table->boolean('message_sync_enabled')->default(false);
            $table->string('subscribed_apps_status')->nullable();
            $table->string('access_token_reference')->nullable();
            $table->text('last_error')->nullable();
            $table->json('raw_meta_response')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamp('last_message_webhook_at')->nullable();
            $table->timestamp('last_account_update_webhook_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('active_slot', 'wa_connections_one_active_idx');
            $table->index(['status', 'created_at'], 'wa_connections_status_created_idx');
            $table->index('waba_id', 'wa_connections_waba_idx');
            $table->index('phone_number_id', 'wa_connections_phone_id_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_connections');
    }
};
