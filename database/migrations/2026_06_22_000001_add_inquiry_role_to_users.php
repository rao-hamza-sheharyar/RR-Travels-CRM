<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'inquiry_role')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('inquiry_role', 50)->nullable()->after('role')->index();
            });
        }

        DB::table('users')
            ->where(function ($query): void {
                $query->whereRaw('LOWER(email) = ?', ['arfa.malik@rrtravels.co.uk'])
                    ->orWhereRaw('LOWER(name) = ?', ['arfa malik']);
            })
            ->update(['inquiry_role' => 'inquiry_manager']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'inquiry_role')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('inquiry_role');
            });
        }
    }
};
