<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('esign_document_attachments')) {
            return;
        }

        Schema::create('esign_document_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('esign_document_id')->constrained('esign_documents')->cascadeOnDelete();
            $table->string('original_name');
            $table->string('file_path');
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('esign_document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('esign_document_attachments');
    }
};
