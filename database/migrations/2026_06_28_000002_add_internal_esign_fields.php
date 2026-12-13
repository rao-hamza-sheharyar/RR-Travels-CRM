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
            if (! Schema::hasColumn('esign_documents', 'provider')) {
                $table->string('provider', 40)->default('internal')->after('status')->index();
            }
            if (! Schema::hasColumn('esign_documents', 'signing_token')) {
                $table->string('signing_token', 96)->nullable()->unique()->after('provider');
            }
            if (! Schema::hasColumn('esign_documents', 'token_expires_at')) {
                $table->timestamp('token_expires_at')->nullable()->after('signing_token');
            }
            if (! Schema::hasColumn('esign_documents', 'signed_name')) {
                $table->string('signed_name')->nullable()->after('completed_at');
            }
            if (! Schema::hasColumn('esign_documents', 'signed_ip')) {
                $table->string('signed_ip', 64)->nullable()->after('signed_name');
            }
            if (! Schema::hasColumn('esign_documents', 'signed_user_agent')) {
                $table->string('signed_user_agent', 512)->nullable()->after('signed_ip');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('esign_documents')) {
            return;
        }

        Schema::table('esign_documents', function (Blueprint $table): void {
            foreach (['signed_user_agent', 'signed_ip', 'signed_name', 'token_expires_at', 'signing_token', 'provider'] as $column) {
                if (Schema::hasColumn('esign_documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
