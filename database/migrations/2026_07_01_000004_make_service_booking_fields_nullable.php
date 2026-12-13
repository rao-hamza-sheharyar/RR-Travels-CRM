<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bookings')) {
            return;
        }

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($this->stringColumns() as $column => $length) {
            $this->modifyColumn($column, "VARCHAR({$length}) NULL");
        }

        foreach ($this->dateColumns() as $column) {
            $this->modifyColumn($column, 'DATE NULL');
        }

        foreach ($this->decimalColumns() as $column) {
            $this->modifyColumn($column, 'DECIMAL(12,2) NULL DEFAULT NULL');
        }

        foreach ($this->integerColumns() as $column) {
            $this->modifyColumn($column, 'INT UNSIGNED NULL DEFAULT NULL');
        }

        foreach ($this->textColumns() as $column) {
            $this->modifyColumn($column, 'TEXT NULL');
        }
    }

    public function down(): void
    {
        // Intentionally no-op: reverting to NOT NULL can break existing non-flight bookings.
    }

    private function modifyColumn(string $column, string $definition): void
    {
        if (! Schema::hasColumn('bookings', $column)) {
            return;
        }

        DB::statement("ALTER TABLE bookings MODIFY {$column} {$definition}");
    }

    private function stringColumns(): array
    {
        return [
            'visa_destination_country' => 120,
            'visa_type' => 120,
            'visa_purpose' => 180,
            'visa_entry_type' => 80,
            'visa_validity' => 120,
            'visa_processing_type' => 80,
            'visa_supplier' => 140,
            'visa_supplier_agent' => 120,
            'visa_supplier_reference' => 120,
            'hotel_name' => 180,
            'hotel_country' => 120,
            'hotel_city' => 120,
            'hotel_room_type' => 120,
            'hotel_meal_plan' => 120,
            'hotel_guest_type' => 80,
            'lead_guest_name' => 160,
            'lead_guest_email' => 160,
            'lead_guest_mobile' => 80,
            'hotel_supplier' => 140,
            'hotel_supplier_agent' => 120,
            'hotel_supplier_reference' => 120,
            'hotel_confirmation_no' => 120,
            'hotel_voucher_no' => 120,
            'transport_pickup_location' => 180,
            'transport_dropoff_location' => 180,
            'transport_pickup_time' => 20,
            'transport_vehicle_type' => 120,
            'transport_supplier' => 140,
            'transport_supplier_reference' => 120,
        ];
    }

    private function dateColumns(): array
    {
        return [
            'visa_expected_travel_date',
            'visa_documents_submission_date',
            'visa_appointment_date',
            'visa_submission_date',
            'visa_decision_date',
            'visa_passport_collection_date',
            'hotel_check_in_date',
            'hotel_check_out_date',
            'transport_pickup_date',
        ];
    }

    private function decimalColumns(): array
    {
        return [
            'visa_fee_embassy',
            'visa_service_charge',
            'visa_other_charge',
            'visa_total_amount',
            'hotel_room_charges',
            'hotel_tax',
            'hotel_service_charge',
            'hotel_other_charges',
            'hotel_total_amount',
            'transport_cost',
            'transport_service_charge',
            'transport_total_amount',
        ];
    }

    private function integerColumns(): array
    {
        return [
            'visa_applicants',
            'hotel_nights',
            'hotel_rooms',
            'transport_passenger_count',
        ];
    }

    private function textColumns(): array
    {
        return [
            'transport_notes',
            'service_documents_note',
        ];
    }
};
