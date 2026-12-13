<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_messages', 'read_at')) {
                $table->timestamp('read_at')->nullable();
            }
            if (! Schema::hasColumn('whatsapp_messages', 'seen_at')) {
                $table->timestamp('seen_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            if (Schema::hasColumn('whatsapp_messages', 'seen_at')) {
                $table->dropColumn('seen_at');
            }
            if (Schema::hasColumn('whatsapp_messages', 'read_at')) {
                $table->dropColumn('read_at');
            }
        });
    }
};
