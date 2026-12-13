<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_link_requests', 'stripe_payment_link_id')) {
            Schema::table('payment_link_requests', function (Blueprint $table): void {
                $table->string('stripe_payment_link_id')->nullable()->after('stripe_checkout_session_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_link_requests', 'stripe_payment_link_id')) {
            Schema::table('payment_link_requests', function (Blueprint $table): void {
                $table->dropIndex(['stripe_payment_link_id']);
                $table->dropColumn('stripe_payment_link_id');
            });
        }
    }
};
