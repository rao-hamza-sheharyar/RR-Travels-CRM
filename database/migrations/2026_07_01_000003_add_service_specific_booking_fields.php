<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            foreach ($this->stringColumns() as $column => $length) {
                if (! Schema::hasColumn('bookings', $column)) {
                    $table->string($column, $length)->nullable();
                }
            }

            foreach ($this->dateColumns() as $column => $after) {
                if (! Schema::hasColumn('bookings', $column)) {
                    $table->date($column)->nullable();
                }
            }

            foreach ($this->decimalColumns() as $column => $after) {
                if (! Schema::hasColumn('bookings', $column)) {
                    $table->decimal($column, 12, 2)->nullable();
                }
            }

            foreach ($this->integerColumns() as $column => $after) {
                if (! Schema::hasColumn('bookings', $column)) {
                    $table->unsignedInteger($column)->nullable();
                }
            }

            foreach ($this->textColumns() as $column => $after) {
                if (! Schema::hasColumn('bookings', $column)) {
                    $table->text($column)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            foreach (array_reverse(array_keys($this->allColumns())) as $column) {
                if (Schema::hasColumn('bookings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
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
            'visa_expected_travel_date' => 'visa_validity',
            'visa_documents_submission_date' => 'visa_expected_travel_date',
            'visa_appointment_date' => 'visa_supplier_reference',
            'visa_submission_date' => 'visa_appointment_date',
            'visa_decision_date' => 'visa_submission_date',
            'visa_passport_collection_date' => 'visa_decision_date',
            'hotel_check_in_date' => 'hotel_city',
            'hotel_check_out_date' => 'hotel_check_in_date',
            'transport_pickup_date' => 'transport_dropoff_location',
        ];
    }

    private function decimalColumns(): array
    {
        return [
            'visa_fee_embassy' => 'visa_processing_type',
            'visa_service_charge' => 'visa_fee_embassy',
            'visa_other_charge' => 'visa_service_charge',
            'visa_total_amount' => 'visa_other_charge',
            'hotel_room_charges' => 'hotel_voucher_no',
            'hotel_tax' => 'hotel_room_charges',
            'hotel_service_charge' => 'hotel_tax',
            'hotel_other_charges' => 'hotel_service_charge',
            'hotel_total_amount' => 'hotel_other_charges',
            'transport_cost' => 'transport_supplier_reference',
            'transport_service_charge' => 'transport_cost',
            'transport_total_amount' => 'transport_service_charge',
        ];
    }

    private function integerColumns(): array
    {
        return [
            'visa_applicants' => 'visa_type',
            'hotel_nights' => 'hotel_check_out_date',
            'hotel_rooms' => 'hotel_nights',
            'transport_passenger_count' => 'transport_vehicle_type',
        ];
    }

    private function textColumns(): array
    {
        return [
            'transport_notes' => 'transport_total_amount',
            'service_documents_note' => 'transport_notes',
        ];
    }

    private function allColumns(): array
    {
        return $this->stringColumns() + $this->dateColumns() + $this->decimalColumns() + $this->integerColumns() + $this->textColumns();
    }
};


