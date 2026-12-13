<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_contact_book')) {
            Schema::create('crm_contact_book', function (Blueprint $table): void {
                $table->id();
                $table->string('normalized_phone')->unique();
                $table->string('name')->nullable();
                $table->string('phone')->nullable();
                $table->string('source')->nullable();
                $table->timestamps();
            });
        } else {
            Schema::table('crm_contact_book', function (Blueprint $table): void {
                if (! Schema::hasColumn('crm_contact_book', 'normalized_phone')) {
                    $table->string('normalized_phone')->nullable()->index();
                }
                if (! Schema::hasColumn('crm_contact_book', 'name')) {
                    $table->string('name')->nullable();
                }
                if (! Schema::hasColumn('crm_contact_book', 'phone')) {
                    $table->string('phone')->nullable();
                }
                if (! Schema::hasColumn('crm_contact_book', 'source')) {
                    $table->string('source')->nullable();
                }
                if (! Schema::hasColumn('crm_contact_book', 'created_at')) {
                    $table->timestamps();
                }
            });
        }

        if (! Schema::hasTable('whatsapp_archive_imports')) {
            Schema::create('whatsapp_archive_imports', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('conversation_id')->nullable()->constrained('whatsapp_conversations')->nullOnDelete();
                $table->string('original_filename');
                $table->string('stored_path');
                $table->string('checksum', 64)->index();
                $table->json('stats')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('whatsapp_archive_messages')) {
            Schema::create('whatsapp_archive_messages', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('import_id')->constrained('whatsapp_archive_imports')->cascadeOnDelete();
                $table->foreignId('conversation_id')->nullable()->constrained('whatsapp_conversations')->nullOnDelete();
                $table->string('normalized_phone')->nullable()->index();
                $table->string('sender_name')->nullable();
                $table->string('sender_phone')->nullable();
                $table->text('message_body');
                $table->timestamp('message_at')->nullable()->index();
                $table->text('raw_line')->nullable();
                $table->json('raw_payload')->nullable();
                $table->timestamps();
                $table->index(['conversation_id', 'message_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_archive_messages');
        Schema::dropIfExists('whatsapp_archive_imports');
    }
};
