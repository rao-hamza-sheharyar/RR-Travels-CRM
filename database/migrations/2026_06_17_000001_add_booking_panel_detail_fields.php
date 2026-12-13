<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $this->stringColumn($table, 'customer_phone', 'customer_name', 80);
            $this->stringColumn($table, 'customer_email', 'customer_phone', 160);
            $this->stringColumn($table, 'customer_address', 'customer_email', 180);
            $this->stringColumn($table, 'customer_city', 'customer_address', 120);
            $this->stringColumn($table, 'source', 'customer_city', 80);
            $this->stringColumn($table, 'agent_name', 'source', 120);
            $this->stringColumn($table, 'services', 'agent_name', 160);
            $this->stringColumn($table, 'paying_by', 'paid_amount', 100);
            $this->stringColumn($table, 'receipt_mode', 'paying_by', 100);
            $this->dateColumn($table, 'due_date', 'receipt_mode');
            $this->stringColumn($table, 'flight_supplier', 'due_date', 120);
            $this->stringColumn($table, 'supplier_agent', 'flight_supplier', 120);
            $this->stringColumn($table, 'supplier_reference', 'supplier_agent', 120);
            $this->stringColumn($table, 'departure_airport', 'supplier_reference', 120);
            $this->stringColumn($table, 'destination_airport', 'departure_airport', 120);
            $this->stringColumn($table, 'via', 'destination_airport', 120);
            $this->stringColumn($table, 'flight_type', 'via', 80);
            $this->dateColumn($table, 'return_date', 'flight_type');
            $this->stringColumn($table, 'cabin_class', 'return_date', 80);
            $this->stringColumn($table, 'airline', 'cabin_class', 120);
            $this->stringColumn($table, 'airline_confirmation', 'airline', 80);
            $this->stringColumn($table, 'pnr', 'airline_confirmation', 80);
            $this->stringColumn($table, 'gds', 'pnr', 80);
            $this->dateColumn($table, 'pnr_expiry', 'gds');
            $this->dateColumn($table, 'fare_expiry', 'pnr_expiry');
            $this->textColumn($table, 'pnr_details', 'fare_expiry');
            $this->textColumn($table, 'booking_note', 'pnr_details');
            $this->unsignedIntegerColumn($table, 'ticket_cost', 'booking_note');
            $this->unsignedIntegerColumn($table, 'supplier_payable', 'ticket_cost');
            $this->unsignedIntegerColumn($table, 'additional_expenses', 'supplier_payable');
            $this->textColumn($table, 'passenger_rows', 'additional_expenses');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            foreach ([
                'passenger_rows',
                'additional_expenses',
                'supplier_payable',
                'ticket_cost',
                'booking_note',
                'pnr_details',
                'fare_expiry',
                'pnr_expiry',
                'gds',
                'pnr',
                'airline_confirmation',
                'airline',
                'cabin_class',
                'return_date',
                'flight_type',
                'via',
                'destination_airport',
                'departure_airport',
                'supplier_reference',
                'supplier_agent',
                'flight_supplier',
                'due_date',
                'receipt_mode',
                'paying_by',
                'services',
                'agent_name',
                'source',
                'customer_city',
                'customer_address',
                'customer_email',
                'customer_phone',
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

    private function textColumn(Blueprint $table, string $column, string $after): void
    {
        if (! Schema::hasColumn('bookings', $column)) {
            $table->text($column)->nullable()->after($after);
        }
    }

    private function unsignedIntegerColumn(Blueprint $table, string $column, string $after): void
    {
        if (! Schema::hasColumn('bookings', $column)) {
            $table->unsignedInteger($column)->default(0)->after($after);
        }
    }
};
