<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $this->dateColumn($table, 'booking_date', 'booking_no');
            $this->stringColumn($table, 'booking_brand', 'agent_name', 120);
            $this->stringColumn($table, 'postal_code', 'customer_city', 40);
            $this->stringColumn($table, 'phone_no', 'customer_phone', 80);
            $this->unsignedIntegerColumn($table, 'basic_cost', 'supplier_payable');
            $this->unsignedIntegerColumn($table, 'tax_cost', 'basic_cost');
            $this->unsignedIntegerColumn($table, 'apc_cost', 'tax_cost');
            $this->unsignedIntegerColumn($table, 'safi_cost', 'apc_cost');
            $this->unsignedIntegerColumn($table, 'bank_fee', 'additional_expenses');
            $this->unsignedIntegerColumn($table, 'card_fee', 'bank_fee');
            $this->unsignedIntegerColumn($table, 'apc_payable', 'card_fee');
            $this->unsignedIntegerColumn($table, 'misc_fee', 'apc_payable');
            $this->unsignedIntegerColumn($table, 'sale_price', 'misc_fee');
            $this->stringColumn($table, 'passenger_title', 'passenger_rows', 40);
            $this->stringColumn($table, 'passenger_first_name', 'passenger_title', 120);
            $this->stringColumn($table, 'passenger_middle_name', 'passenger_first_name', 120);
            $this->stringColumn($table, 'passenger_surname', 'passenger_middle_name', 120);
            $this->dateColumn($table, 'passenger_dob', 'passenger_surname');
            $this->stringColumn($table, 'passenger_type', 'passenger_dob', 40);
            $this->unsignedIntegerColumn($table, 'passenger_flight_total', 'passenger_type');
            $this->unsignedIntegerColumn($table, 'passenger_hotel_total', 'passenger_flight_total');
            $this->unsignedIntegerColumn($table, 'passenger_cab_total', 'passenger_hotel_total');
            $this->unsignedIntegerColumn($table, 'passenger_fee', 'passenger_cab_total');
            $this->unsignedIntegerColumn($table, 'passenger_total', 'passenger_fee');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            foreach ([
                'passenger_total',
                'passenger_fee',
                'passenger_cab_total',
                'passenger_hotel_total',
                'passenger_flight_total',
                'passenger_type',
                'passenger_dob',
                'passenger_surname',
                'passenger_middle_name',
                'passenger_first_name',
                'passenger_title',
                'sale_price',
                'misc_fee',
                'apc_payable',
                'card_fee',
                'bank_fee',
                'safi_cost',
                'apc_cost',
                'tax_cost',
                'basic_cost',
                'phone_no',
                'postal_code',
                'booking_date',
                'booking_brand',
            ] as $column) {
                if (Schema::hasColumn('bookings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    private function stringColumn(Blueprint $table, string $column, string $after, int $length): void
    {
        if (! Schema::hasColumn('bookings', $column)) {
            $table->string($column, $length)->nullable()->after($after);
        }
    }

    private function dateColumn(Blueprint $table, string $column, string $after): void
    {
        if (! Schema::hasColumn('bookings', $column)) {
            $table->date($column)->nullable()->after($after);
        }
    }

    private function unsignedIntegerColumn(Blueprint $table, string $column, string $after): void
    {
        if (! Schema::hasColumn('bookings', $column)) {
            $table->unsignedInteger($column)->default(0)->after($after);
        }
    }
};
