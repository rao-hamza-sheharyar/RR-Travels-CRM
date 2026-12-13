<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'attendance_leave_days',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId(
                    'user_id'
                )
                    ->constrained('users')
                    ->cascadeOnDelete();

                $table->date(
                    'attendance_date'
                );

                $table->string(
                    'leave_type',
                    30
                )->default(
                    'approved_leave'
                );

                $table->string(
                    'note',
                    500
                )->nullable();

                $table->foreignId(
                    'marked_by'
                )
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamps();

                $table->unique([
                    'user_id',
                    'attendance_date',
                ]);

                $table->index(
                    'attendance_date'
                );

                $table->index(
                    'leave_type'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'attendance_leave_days'
        );
    }
};
