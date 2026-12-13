<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateDemoCrmJourney extends Command
{
    protected $signature = 'crm:create-demo-journey {--force : Create or update the demo journey without confirmation}';

    protected $aliases = ['crm:create-demo-booking'];

    protected $description = 'Create one safe linked demo lead, customer, booking, payment, task, visa case, and airline quote.';

    public function handle(): int
    {
        if (! $this->option('force') && ! $this->confirm('Create/update one RR Travels demo journey?')) {
            $this->warn('No changes made.');

            return self::SUCCESS;
        }

        $now = now();
        $customerName = 'Cyrus Paddy';
        $bookingNo = 'RR-1001';
        $invoiceNo = 'INV-'.$now->copy()->timezone('Asia/Karachi')->format('Y').'-5001';

        DB::transaction(function () use ($now, $customerName, $bookingNo, $invoiceNo): void {
            $this->upsertBy('crm_customers', 'name', [
                'name' => $customerName,
                'phone' => '+447425741864',
                'email' => 'cypad@yahoo.com',
                'city' => 'London SW1A 1AA',
                'passport_no' => 'GB5647382',
                'customer_type' => 'Individual',
                'last_trip' => 'London to Casablanca',
                'lifetime_value' => 1250,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->upsertBy('crm_leads', 'name', [
                'name' => $customerName,
                'company' => 'Individual Traveller',
                'phone' => '+447425741864',
                'email' => 'cypad@yahoo.com',
                'destination' => 'Casablanca',
                'stage' => 'Payment Pending',
                'source' => 'WhatsApp',
                'owner' => 'Jenny',
                'travel_date' => '2026-07-12',
                'value' => 400,
                'notes' => 'Demo journey: customer requested 2 passengers London to Casablanca, 12 July to 26 July, budget 400 euro.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->upsertBy('travel_packages', 'title', [
                'title' => 'Casablanca Flight Deal',
                'destination' => 'Casablanca',
                'duration' => '12 July to 26 July',
                'price' => 400,
                'status' => 'Active',
                'includes' => 'Return flight, baggage allowance, ticket support.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $bookingId = $this->upsertBy('bookings', 'booking_no', [
                'booking_no' => $bookingNo,
                'customer_name' => $customerName,
                'customer_phone' => '+447425741864',
                'customer_email' => 'cypad@yahoo.com',
                'customer_address' => '42 Victoria Street',
                'customer_city' => 'London SW1A 1AA',
                'source' => 'WhatsApp',
                'agent_name' => 'Jenny',
                'services' => 'Flight',
                'package_title' => 'Casablanca Flight Deal',
                'destination' => 'Casablanca',
                'departure_date' => '2026-07-12',
                'return_date' => '2026-07-26',
                'pax' => 2,
                'status' => 'Confirmed',
                'total_amount' => 400,
                'paid_amount' => 200,
                'paying_by' => $customerName,
                'receipt_mode' => 'Bank',
                'due_date' => '2026-07-05',
                'flight_supplier' => 'Royal Air Maroc',
                'supplier_agent' => 'RAM Trade Desk',
                'supplier_reference' => 'RAM-DEMO-1001',
                'departure_airport' => 'London Heathrow',
                'destination_airport' => 'Casablanca Mohammed V',
                'via' => 'Direct',
                'flight_type' => 'Return',
                'cabin_class' => 'Economy',
                'airline' => 'Royal Air Maroc',
                'airline_confirmation' => 'AT-CMN-24810',
                'pnr' => 'CMN7RR',
                'gds' => 'World Span',
                'pnr_expiry' => '2026-07-01',
                'fare_expiry' => '2026-07-02',
                'pnr_details' => "AT801 LHR-CMN 12-Jul-2026\nAT800 CMN-LHR 26-Jul-2026",
                'booking_note' => 'Demo booking with linked lead and payment for training.',
                'ticket_cost' => 320,
                'supplier_payable' => 320,
                'additional_expenses' => 20,
                'passenger_rows' => "1. Cyrus Paddy - Adult - Passport GB5647382\n2. Sara Paddy - Adult - Passport GB5647383",
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->upsertBy('payments', 'invoice_no', [
                'invoice_no' => $invoiceNo,
                'customer_name' => $customerName,
                'booking_no' => $bookingNo,
                'amount' => 200,
                'method' => 'Bank',
                'status' => 'Pending',
                'payment_date' => $now->toDateString(),
                'booking_id' => $bookingId,
                'customer_phone' => '+447425741864',
                'customer_email' => 'cypad@yahoo.com',
                'customer_address' => '42 Victoria Street',
                'customer_city' => 'London SW1A 1AA',
                'airline_confirmation' => 'AT-CMN-24810',
                'agent_name' => 'Jenny',
                'departure_airport' => 'London Heathrow',
                'destination_airport' => 'Casablanca Mohammed V',
                'departure_date' => '2026-07-12',
                'return_date' => '2026-07-26',
                'cabin_class' => 'Economy',
                'flight_type' => 'Return',
                'airline' => 'Royal Air Maroc',
                'passenger_rows' => "1. Cyrus Paddy - Adult - Passport GB5647382\n2. Sara Paddy - Adult - Passport GB5647383",
                'booking_fee' => 400,
                'amount_paid' => 200,
                'due_date' => '2026-07-05',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->upsertBy('crm_tasks', 'title', [
                'title' => 'Payment follow-up for Cyrus Paddy',
                'related_to' => $customerName,
                'assignee' => 'Jenny',
                'due_date' => '2026-07-05',
                'priority' => 'High',
                'status' => 'Open',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->upsertBy('airline_quotes', 'route', [
                'airline' => 'Royal Air Maroc',
                'route' => 'LHR-CMN-LHR',
                'price' => 400,
                'availability' => 'Available',
                'quote_date' => $now->toDateString(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->upsertBy('visa_cases', 'customer_name', [
                'customer_name' => $customerName,
                'documents' => 'Passport copy pending; ticket confirmation linked to booking '.$bookingNo,
                'status' => 'Documents Pending',
                'interview_date' => null,
                'notes' => 'Demo visa case linked to same customer journey.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $this->info('Demo CRM journey created/updated: Cyrus Paddy, '.$bookingNo.', '.$invoiceNo.'.');

        return self::SUCCESS;
    }

    private function upsertBy(string $table, string $uniqueColumn, array $attributes): int
    {
        $data = Arr::only($attributes, Schema::getColumnListing($table));
        $key = [$uniqueColumn => $data[$uniqueColumn]];
        $existingId = DB::table($table)->where($key)->value('id');

        if ($existingId) {
            DB::table($table)->where('id', $existingId)->update(Arr::except($data, [$uniqueColumn, 'created_at']));

            return (int) $existingId;
        }

        return (int) DB::table($table)->insertGetId($data);
    }
}
