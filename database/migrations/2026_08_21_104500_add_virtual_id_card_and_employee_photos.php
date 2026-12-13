<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'employee_cards',
            function (Blueprint $table): void {
                $table
                    ->text('credential_encrypted')
                    ->nullable()
                    ->after('credential_hash');
            }
        );

        Schema::create(
            'employee_id_photos',
            function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();

                $table->string(
                    'approved_path',
                    500
                )->nullable();

                $table->string(
                    'pending_path',
                    500
                )->nullable();

                $table
                    ->string('status', 20)
                    ->default('missing')
                    ->index();

                $table->timestamp(
                    'submitted_at'
                )->nullable();

                $table->timestamp(
                    'approved_at'
                )->nullable();

                $table->unsignedBigInteger(
                    'approved_by'
                )->nullable();

                $table->timestamp(
                    'rejected_at'
                )->nullable();

                $table->unsignedBigInteger(
                    'rejected_by'
                )->nullable();

                $table->string(
                    'rejection_reason',
                    500
                )->nullable();

                $table->timestamps();
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'employee_id_photos'
        );

        Schema::table(
            'employee_cards',
            function (Blueprint $table): void {
                $table->dropColumn(
                    'credential_encrypted'
                );
            }
        );
    }
};
