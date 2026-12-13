<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('esign_documents')) {
            return;
        }

        Schema::create('esign_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('crm_customers')->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->foreignId('booking_receipt_id')->nullable()->constrained('booking_receipts')->nullOnDelete();
            $table->string('document_type', 80);
            $table->string('envelope_id')->nullable()->unique();
            $table->string('recipient_name');
            $table->string('recipient_email');
            $table->string('status', 40)->default('draft')->index();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('source_pdf_path')->nullable();
            $table->string('signed_pdf_path')->nullable();
            $table->string('signing_url')->nullable();
            $table->json('provider_payload')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index('booking_id');
            $table->index(['document_type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esign_documents');
    }
};
