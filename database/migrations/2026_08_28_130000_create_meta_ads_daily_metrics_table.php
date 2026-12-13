<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_ads_daily_metrics', function (Blueprint $table) {
            $table->id();
            $table->date('report_date');
            $table->string('market', 32);
            $table->string('ad_id', 32);
            $table->string('ad_name');
            $table->string('effective_status', 64)->nullable();
            $table->decimal('spend', 12, 2)->default(0);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('reach')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->unsignedBigInteger('link_clicks')->default(0);
            $table->decimal('ctr', 10, 4)->default(0);
            $table->decimal('link_ctr', 10, 4)->default(0);
            $table->decimal('cpc', 12, 4)->default(0);
            $table->decimal('link_cpc', 12, 4)->nullable();
            $table->decimal('cpm', 12, 4)->default(0);
            $table->decimal('frequency', 10, 4)->default(0);
            $table->unsignedInteger('leads')->default(0);
            $table->decimal('cpl', 12, 4)->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->unique(['report_date', 'ad_id']);
            $table->index(['market', 'report_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_ads_daily_metrics');
    }
};
