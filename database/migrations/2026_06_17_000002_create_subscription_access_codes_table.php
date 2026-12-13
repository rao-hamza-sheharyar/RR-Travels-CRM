<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_access_codes')) {
            Schema::create('subscription_access_codes', function (Blueprint $table): void {
                $table->id();
                $table->string('label')->nullable();
                $table->string('code_hash', 64)->unique();
                $table->unsignedInteger('max_uses')->default(1);
                $table->unsignedInteger('used_count')->default(0);
                $table->timestamp('expires_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('subscription_access_code_redemptions')) {
            Schema::create('subscription_access_code_redemptions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('subscription_access_code_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('ip_address', 64)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('used_at');
                $table->timestamps();

                $table->index(['user_id', 'used_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_access_code_redemptions');
        Schema::dropIfExists('subscription_access_codes');
    }
};
