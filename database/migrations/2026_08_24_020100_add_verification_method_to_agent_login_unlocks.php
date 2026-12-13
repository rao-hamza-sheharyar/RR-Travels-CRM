<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'agent_login_unlocks',
            function (Blueprint $table): void {
                $table->string(
                    'verification_method',
                    64
                )
                    ->nullable()
                    ->after('token_hash');

                $table->index(
                    'verification_method'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'agent_login_unlocks',
            function (Blueprint $table): void {
                $table->dropIndex([
                    'verification_method',
                ]);

                $table->dropColumn(
                    'verification_method'
                );
            }
        );
    }
};
