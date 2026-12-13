<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_consents')) {
            Schema::create('user_consents', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->boolean('consent_given');
                $table->string('consent_purpose', 80)->index();
                $table->timestamp('consented_at')->index();
                $table->string('source', 60)->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('personal_data_access_logs')) {
            Schema::create('personal_data_access_logs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('employee_id')->nullable()->index();
                $table->string('action', 30)->index();
                $table->string('subject_type', 60)->nullable()->index();
                $table->unsignedBigInteger('subject_id')->nullable()->index();
                $table->string('route', 255)->nullable();
                $table->string('method', 12)->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at')->index();
            });
        }

        if (! Schema::hasTable('gdpr_erasure_requests')) {
            Schema::create('gdpr_erasure_requests', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('customer_id')->nullable()->index();
                $table->string('subject_reference', 64)->index();
                $table->unsignedBigInteger('requested_by')->nullable()->index();
                $table->string('status', 30)->default('completed')->index();
                $table->text('reason');
                $table->json('result_summary')->nullable();
                $table->timestamp('requested_at');
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('booking_passengers') && ! Schema::hasColumn('booking_passengers', 'passport_no')) {
            Schema::table('booking_passengers', function (Blueprint $table): void {
                $table->text('passport_no')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Privacy migrations are intentionally forward-only to avoid accidental loss of compliance evidence.
    }
};
