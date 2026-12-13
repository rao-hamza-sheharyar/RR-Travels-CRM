<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'agent_attendance',
            function (Blueprint $table): void {
                $table->timestamp(
                    'scheduled_start_at'
                )
                    ->nullable()
                    ->after('checked_in_at');

                $table->timestamp(
                    'scheduled_end_at'
                )
                    ->nullable()
                    ->after('scheduled_start_at');

                $table->timestamp(
                    'checked_out_at'
                )
                    ->nullable()
                    ->after('scheduled_end_at');

                $table->timestamp(
                    'last_activity_at'
                )
                    ->nullable()
                    ->after('checked_out_at');

                $table->unsignedInteger(
                    'late_minutes'
                )
                    ->default(0)
                    ->after('status');

                $table->unsignedInteger(
                    'early_leave_minutes'
                )
                    ->default(0)
                    ->after('late_minutes');

                $table->unsignedInteger(
                    'worked_minutes'
                )
                    ->nullable()
                    ->after('early_leave_minutes');

                $table->string(
                    'check_out_method',
                    40
                )
                    ->nullable()
                    ->after('worked_minutes');
            }
        );

        Schema::create(
            'attendance_policies',
            function (Blueprint $table): void {
                $table->id();

                $table->string(
                    'timezone',
                    80
                );

                $table->string(
                    'shift_start',
                    5
                );

                $table->string(
                    'shift_end',
                    5
                );

                $table->unsignedSmallInteger(
                    'grace_minutes'
                )->default(5);

                $table->json(
                    'working_days'
                );

                $table->timestamps();
            }
        );

        DB::table(
            'attendance_policies'
        )->insert([
            'id' => 1,

            'timezone' =>
                'Asia/Karachi',

            'shift_start' =>
                '14:00',

            'shift_end' =>
                '22:00',

            'grace_minutes' =>
                5,

            'working_days' =>
                json_encode(
                    [1, 2, 3, 4, 5, 6],
                    JSON_THROW_ON_ERROR
                ),

            'created_at' =>
                now(),

            'updated_at' =>
                now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'attendance_policies'
        );

        Schema::table(
            'agent_attendance',
            function (Blueprint $table): void {
                $table->dropColumn([
                    'scheduled_start_at',
                    'scheduled_end_at',
                    'checked_out_at',
                    'last_activity_at',
                    'late_minutes',
                    'early_leave_minutes',
                    'worked_minutes',
                    'check_out_method',
                ]);
            }
        );
    }
};
