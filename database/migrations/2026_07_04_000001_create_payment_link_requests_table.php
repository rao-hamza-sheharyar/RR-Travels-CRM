<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_link_requests')) {
            Schema::create('payment_link_requests', function (Blueprint $table): void {
                $table->id();
                $table->string('request_no')->unique()->nullable();
                $table->foreignId('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('crm_customers')->nullOnDelete();
                $table->foreignId('lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
                $table->foreignId('agent_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('finance_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('customer_name');
                $table->string('customer_email')->nullable();
                $table->string('customer_phone')->nullable();
                $table->decimal('amount', 10, 2);
                $table->string('currency', 8)->default('gbp');
                $table->text('description')->nullable();
                $table->string('status', 40)->default('pending');
                $table->string('stripe_checkout_session_id')->nullable()->index();
                $table->string('stripe_payment_intent_id')->nullable()->index();
                $table->text('stripe_payment_link_url')->nullable();
                $table->string('stripe_payment_status', 40)->nullable();
                $table->decimal('paid_amount', 10, 2)->nullable();
                $table->string('paid_currency', 8)->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->text('finance_note')->nullable();
                $table->text('agent_note')->nullable();
                $table->text('rejection_reason')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
                $table->index(['agent_id', 'status']);
                $table->index(['booking_id', 'status']);
            });
        }

        if (! Schema::hasTable('payment_link_request_events')) {
            Schema::create('payment_link_request_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('payment_link_request_id')->constrained('payment_link_requests')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('event_type', 80);
                $table->text('message')->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->index(['payment_link_request_id', 'created_at'], 'plr_events_request_created_idx');
                $table->index('event_type');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_link_request_events');
        Schema::dropIfExists('payment_link_requests');
    }
};
