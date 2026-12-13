<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_error_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 32)->default('backend');
            $table->string('level', 32)->default('error');
            $table->string('exception_class')->nullable();
            $table->text('message');
            $table->string('method', 16)->nullable();
            $table->string('route')->nullable();
            $table->string('url')->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->string('browser')->nullable();
            $table->longText('stack_trace')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['source', 'created_at'], 'crm_error_logs_source_created_idx');
            $table->index(['user_id', 'created_at'], 'crm_error_logs_user_created_idx');
            $table->index(['resolved_at', 'created_at'], 'crm_error_logs_resolved_created_idx');
            $table->index(['status_code', 'created_at'], 'crm_error_logs_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_error_logs');
    }
};
