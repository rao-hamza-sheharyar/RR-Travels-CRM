<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'employee_attendance_profiles',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('user_id')
                    ->unique()
                    ->constrained('users')
                    ->cascadeOnDelete();

                $table->string(
                    'employee_code',
                    40
                )->unique();

                $table->string(
                    'display_name',
                    160
                );

                $table->string(
                    'designation',
                    160
                );

                $table->string(
                    'department',
                    160
                );

                $table->string(
                    'card_style',
                    40
                )->default('senior');

                $table->boolean(
                    'attendance_required'
                )->default(true);

                $table->timestamps();

                $table->index(
                    'attendance_required'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'employee_attendance_profiles'
        );
    }
};
