<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'employee_card_visual_profiles',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('user_id')
                    ->unique()
                    ->constrained('users')
                    ->cascadeOnDelete();

                $table->foreignId(
                    'employee_card_id'
                )
                    ->constrained(
                        'employee_cards'
                    )
                    ->cascadeOnDelete();

                $table->json('signature');

                $table->unsignedSmallInteger(
                    'sample_count'
                )->default(3);

                $table->timestamp(
                    'enrolled_at'
                );

                $table->string(
                    'enrolled_ip',
                    45
                )->nullable();

                $table->text(
                    'user_agent'
                )->nullable();

                $table->timestamps();

                $table->index(
                    'employee_card_id'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'employee_card_visual_profiles'
        );
    }
};
