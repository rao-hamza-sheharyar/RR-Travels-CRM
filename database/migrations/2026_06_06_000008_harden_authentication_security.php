<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'last_login_at')) {
                $table->timestamp('last_login_at')->nullable()->after('status');
            }

            if (! Schema::hasColumn('users', 'last_login_ip')) {
                $table->string('last_login_ip', 64)->nullable()->after('last_login_at');
            }

            if (! Schema::hasColumn('users', 'last_user_agent')) {
                $table->string('last_user_agent')->nullable()->after('last_login_ip');
            }
        });

        Schema::create('login_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email', 160);
            $table->string('status', 32);
            $table->string('ip_address', 64)->nullable();
            $table->string('user_agent')->nullable();
            $table->boolean('suspicious')->default(false);
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->index(['email', 'created_at'], 'login_events_email_created_idx');
            $table->index(['ip_address', 'created_at'], 'login_events_ip_created_idx');
            $table->index(['user_id', 'created_at'], 'login_events_user_created_idx');
            $table->index(['suspicious', 'created_at'], 'login_events_suspicious_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_events');

        Schema::table('users', function (Blueprint $table): void {
            foreach (['last_user_agent', 'last_login_ip', 'last_login_at'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
