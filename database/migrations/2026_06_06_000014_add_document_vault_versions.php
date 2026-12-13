<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_documents', function (Blueprint $table): void {
            if (! Schema::hasColumn('customer_documents', 'current_version')) {
                $table->unsignedInteger('current_version')->default(1)->after('notes');
            }
        });

        Schema::create('customer_document_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_document_id')->constrained('customer_documents')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['customer_document_id', 'version'], 'document_versions_unique_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_document_versions');

        Schema::table('customer_documents', function (Blueprint $table): void {
            if (Schema::hasColumn('customer_documents', 'current_version')) {
                $table->dropColumn('current_version');
            }
        });
    }
};
