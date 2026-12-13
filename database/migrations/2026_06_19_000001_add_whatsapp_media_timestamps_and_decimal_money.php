<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_messages', 'media_id')) {
                $table->string('media_id')->nullable()->after('media_url');
            }
            if (! Schema::hasColumn('whatsapp_messages', 'filename')) {
                $table->string('filename')->nullable()->after('media_id');
            }
            if (! Schema::hasColumn('whatsapp_messages', 'mime_type')) {
                $table->string('mime_type', 160)->nullable()->after('filename');
            }
            if (! Schema::hasColumn('whatsapp_messages', 'caption')) {
                $table->text('caption')->nullable()->after('mime_type');
            }
            if (! Schema::hasColumn('whatsapp_messages', 'local_path')) {
                $table->string('local_path', 500)->nullable()->after('caption');
            }
            if (! Schema::hasColumn('whatsapp_messages', 'whatsapp_timestamp')) {
                $table->timestamp('whatsapp_timestamp')->nullable()->index()->after('local_path');
            }
            if (! Schema::hasColumn('whatsapp_messages', 'sent_at')) {
                $table->timestamp('sent_at')->nullable()->index()->after('whatsapp_timestamp');
            }
        });

        Schema::table('bookings', function (Blueprint $table): void {
            foreach ($this->bookingMoneyColumns() as $column) {
                if (Schema::hasColumn('bookings', $column)) {
                    $table->decimal($column, 12, 2)->default(0)->change();
                }
            }
        });

        Schema::table('payments', function (Blueprint $table): void {
            foreach (['amount', 'booking_fee', 'amount_paid'] as $column) {
                if (Schema::hasColumn('payments', $column)) {
                    $table->decimal($column, 12, 2)->default(0)->change();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            foreach (['sent_at', 'whatsapp_timestamp', 'local_path', 'caption', 'mime_type', 'filename', 'media_id'] as $column) {
                if (Schema::hasColumn('whatsapp_messages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function bookingMoneyColumns(): array
    {
        return [
            'total_amount', 'paid_amount', 'ticket_cost', 'supplier_payable',
            'basic_cost', 'tax_cost', 'apc_cost', 'safi_cost',
            'additional_expenses', 'bank_fee', 'card_fee', 'apc_payable',
            'misc_fee', 'sale_price', 'passenger_flight_total',
            'passenger_hotel_total', 'passenger_cab_total', 'passenger_fee',
            'passenger_total',
        ];
    }
};
