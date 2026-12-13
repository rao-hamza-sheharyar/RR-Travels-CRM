<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('realtime_notifications', function (Blueprint $table): void {
            if (! Schema::hasColumn('realtime_notifications', 'event_key')) {
                $table->string('event_key', 80)->nullable()->after('role');
            }

            if (! Schema::hasColumn('realtime_notifications', 'email_to')) {
                $table->string('email_to')->nullable()->after('link');
            }

            if (! Schema::hasColumn('realtime_notifications', 'email_sent_at')) {
                $table->timestamp('email_sent_at')->nullable()->after('email_to');
            }

            if (! Schema::hasColumn('realtime_notifications', 'email_error')) {
                $table->string('email_error')->nullable()->after('email_sent_at');
            }

            $table->index(['event_key', 'created_at'], 'notifications_event_created_idx');
            $table->index(['email_sent_at', 'created_at'], 'notifications_email_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('realtime_notifications', function (Blueprint $table): void {
            $table->dropIndex('notifications_email_created_idx');
            $table->dropIndex('notifications_event_created_idx');

            foreach (['email_error', 'email_sent_at', 'email_to', 'event_key'] as $column) {
                if (Schema::hasColumn('realtime_notifications', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
