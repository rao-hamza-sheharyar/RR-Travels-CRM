<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tawaf_lead_workflows', function (Blueprint $table) {
            $table->unsignedBigInteger('enquiry_id')->primary();
            $table->string('workflow_status', 30)->default('new')->index();
            $table->unsignedBigInteger('assigned_user_id')->nullable()->index();
            $table->unsignedBigInteger('handled_user_id')->nullable();
            $table->dateTime('handled_at')->nullable();
            $table->dateTime('follow_up_at')->nullable()->index();
            $table->timestamps();

            $table->foreign('enquiry_id')
                ->references('id')->on('tawaf_enquiries')
                ->restrictOnDelete();
        });

        Schema::create('tawaf_lead_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('enquiry_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 40);
            $table->json('changes')->nullable();
            $table->text('note')->nullable();
            $table->dateTime('created_at');

            $table->index(['enquiry_id', 'created_at']);

            $table->foreign('enquiry_id')
                ->references('id')->on('tawaf_enquiries')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tawaf_lead_activities');
        Schema::dropIfExists('tawaf_lead_workflows');
    }
};
