<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_drafts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('draft_batch_id')->index();
            $table->string('resource_type', 80);
            $table->unsignedBigInteger('resource_id');
            $table->string('root_type', 80);
            $table->unsignedBigInteger('root_id');
            $table->string('lifecycle_status', 20)->default('draft');
            $table->timestamp('drafted_at');
            $table->foreignId('drafted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('draft_reason')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->foreignId('restored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['resource_type', 'resource_id', 'lifecycle_status'], 'crm_drafts_resource_status_idx');
            $table->index(['root_type', 'root_id', 'lifecycle_status'], 'crm_drafts_root_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_drafts');
    }
};
