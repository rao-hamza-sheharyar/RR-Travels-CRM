<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('esign_documents')) {
            return;
        }

        Schema::table('esign_documents', function (Blueprint $table): void {
            if (! Schema::hasColumn('esign_documents', 'email_sent_at')) {
                $table->timestamp('email_sent_at')->nullable()->after('sent_at');
            }
            if (! Schema::hasColumn('esign_documents', 'email_sent_count')) {
                $table->unsignedInteger('email_sent_count')->default(0)->after('email_sent_at');
            }
            if (! Schema::hasColumn('esign_documents', 'last_email_attempt_at')) {
                $table->timestamp('last_email_attempt_at')->nullable()->after('email_sent_count');
            }
            if (! Schema::hasColumn('esign_documents', 'last_email_error')) {
                $table->text('last_email_error')->nullable()->after('last_email_attempt_at');
            }
            if (! Schema::hasColumn('esign_documents', 'recipient_note')) {
                $table->text('recipient_note')->nullable()->after('recipient_email');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('esign_documents')) {
            return;
        }

        Schema::table('esign_documents', function (Blueprint $table): void {
            foreach (['recipient_note', 'last_email_error', 'last_email_attempt_at', 'email_sent_count', 'email_sent_at'] as $column) {
                if (Schema::hasColumn('esign_documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};