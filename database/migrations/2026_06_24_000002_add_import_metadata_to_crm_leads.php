<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (! Schema::hasColumn('crm_leads', 'imported_at')) {
                $table->timestamp('imported_at')->nullable()->after('last_message_at');
            }

            if (! Schema::hasColumn('crm_leads', 'source_payload')) {
                $table->json('source_payload')->nullable()->after('source_record_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('crm_leads', function (Blueprint $table): void {
            if (Schema::hasColumn('crm_leads', 'source_payload')) {
                $table->dropColumn('source_payload');
            }

            if (Schema::hasColumn('crm_leads', 'imported_at')) {
                $table->dropColumn('imported_at');
            }
        });
    }
};
