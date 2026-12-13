<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            DB::getDriverName() === 'mysql'
            && Schema::hasTable('esign_documents')
            && Schema::hasColumn('esign_documents', 'signing_token')
        ) {
            DB::statement('ALTER TABLE `esign_documents` MODIFY `signing_token` VARCHAR(255) NULL');
        }
    }

    public function down(): void
    {
        // Forward-only: privacy erasure must be able to invalidate an old signing token.
    }
};
