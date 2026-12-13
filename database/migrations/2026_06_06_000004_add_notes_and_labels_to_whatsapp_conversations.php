<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_conversations', 'notes')) {
                $table->text('notes')->nullable()->after('priority');
            }

            if (! Schema::hasColumn('whatsapp_conversations', 'labels')) {
                $table->json('labels')->nullable()->after('notes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            if (Schema::hasColumn('whatsapp_conversations', 'labels')) {
                $table->dropColumn('labels');
            }

            if (Schema::hasColumn('whatsapp_conversations', 'notes')) {
                $table->dropColumn('notes');
            }
        });
    }
};
