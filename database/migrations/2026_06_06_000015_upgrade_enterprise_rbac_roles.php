<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('users')->where('role', 'Super Admin')->exists()) {
            $admin = DB::table('users')
                ->where('role', 'Admin')
                ->orderBy('id')
                ->first();

            if ($admin) {
                DB::table('users')->where('id', $admin->id)->update([
                    'role' => 'Super Admin',
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('users')->where('role', 'Super Admin')->update([
            'role' => 'Admin',
            'updated_at' => now(),
        ]);
    }
};
