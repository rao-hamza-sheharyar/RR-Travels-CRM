<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addRelationshipColumns();
        $this->backfillRelationshipColumns();
        $this->addLookupIndexes();
    }

    public function down(): void
    {
        $this->dropRelationshipColumns();
    }

    private function addRelationshipColumns(): void
    {
        $this->addMissingPaymentDetailColumns();

        Schema::table('bookings', function (Blueprint $table): void {
            if (! Schema::hasColumn('bookings', 'customer_id')) {
                $table->foreignId('customer_id')->nullable()->after('id')->constrained('crm_customers')->nullOnDelete();
            }

            if (! Schema::hasColumn('bookings', 'package_id')) {
                $table->foreignId('package_id')->nullable()->after('customer_id')->constrained('travel_packages')->nullOnDelete();
            }
        });

        Schema::table('payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('payments', 'customer_id')) {
                $table->foreignId('customer_id')->nullable()->after('id')->constrained('crm_customers')->nullOnDelete();
            }

            if (! Schema::hasColumn('payments', 'booking_id')) {
                $table->foreignId('booking_id')->nullable()->after('customer_id')->constrained('bookings')->nullOnDelete();
            }

            if (! Schema::hasColumn('payments', 'agent_id')) {
                $table->foreignId('agent_id')->nullable()->after('booking_id')->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('crm_tasks', function (Blueprint $table): void {
            if (! Schema::hasColumn('crm_tasks', 'customer_id')) {
                $table->foreignId('customer_id')->nullable()->after('id')->constrained('crm_customers')->cascadeOnDelete();
            }

            if (! Schema::hasColumn('crm_tasks', 'lead_id')) {
                $table->foreignId('lead_id')->nullable()->after('customer_id')->constrained('crm_leads')->cascadeOnDelete();
            }

            if (! Schema::hasColumn('crm_tasks', 'assignee_id')) {
                $table->foreignId('assignee_id')->nullable()->after('lead_id')->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('visa_cases', function (Blueprint $table): void {
            if (! Schema::hasColumn('visa_cases', 'customer_id')) {
                $table->foreignId('customer_id')->nullable()->after('id')->constrained('crm_customers')->cascadeOnDelete();
            }
        });

        Schema::table('commissions', function (Blueprint $table): void {
            if (! Schema::hasColumn('commissions', 'user_id')) {
                $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('commissions', 'booking_id')) {
                $table->foreignId('booking_id')->nullable()->after('user_id')->constrained('bookings')->nullOnDelete();
            }
        });
    }

    private function addMissingPaymentDetailColumns(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $columns = [
                'customer_phone' => fn () => $table->string('customer_phone', 80)->nullable()->after('amount'),
                'customer_email' => fn () => $table->string('customer_email', 160)->nullable()->after('customer_phone'),
                'customer_address' => fn () => $table->string('customer_address', 180)->nullable()->after('customer_email'),
                'customer_city' => fn () => $table->string('customer_city', 120)->nullable()->after('customer_address'),
                'airline_confirmation' => fn () => $table->string('airline_confirmation', 80)->nullable()->after('customer_city'),
                'agent_name' => fn () => $table->string('agent_name', 120)->nullable()->after('airline_confirmation'),
                'departure_airport' => fn () => $table->string('departure_airport', 120)->nullable()->after('agent_name'),
                'destination_airport' => fn () => $table->string('destination_airport', 120)->nullable()->after('departure_airport'),
                'departure_date' => fn () => $table->date('departure_date')->nullable()->after('destination_airport'),
                'return_date' => fn () => $table->date('return_date')->nullable()->after('departure_date'),
                'cabin_class' => fn () => $table->string('cabin_class', 80)->nullable()->after('return_date'),
                'flight_type' => fn () => $table->string('flight_type', 80)->nullable()->after('cabin_class'),
                'airline' => fn () => $table->string('airline', 120)->nullable()->after('flight_type'),
                'passenger_rows' => fn () => $table->text('passenger_rows')->nullable()->after('airline'),
                'booking_fee' => fn () => $table->unsignedInteger('booking_fee')->nullable()->after('passenger_rows'),
                'amount_paid' => fn () => $table->unsignedInteger('amount_paid')->nullable()->after('booking_fee'),
                'due_date' => fn () => $table->date('due_date')->nullable()->after('amount_paid'),
            ];

            foreach ($columns as $column => $definition) {
                if (! Schema::hasColumn('payments', $column)) {
                    $definition();
                }
            }
        });
    }

    private function backfillRelationshipColumns(): void
    {
        $customerIds = DB::table('crm_customers')->pluck('id', 'name');
        $packageIds = DB::table('travel_packages')->pluck('id', 'title');
        $bookingIds = DB::table('bookings')->pluck('id', 'booking_no');
        $leadIds = DB::table('crm_leads')->pluck('id', 'name');
        $userIds = DB::table('users')->pluck('id', 'name');

        DB::table('bookings')->whereNull('customer_id')->orderBy('id')->chunkById(200, function ($rows) use ($customerIds, $packageIds): void {
            foreach ($rows as $row) {
                DB::table('bookings')->where('id', $row->id)->update([
                    'customer_id' => $customerIds->get($row->customer_name),
                    'package_id' => $packageIds->get($row->package_title),
                ]);
            }
        });

        DB::table('payments')->whereNull('customer_id')->orderBy('id')->chunkById(200, function ($rows) use ($customerIds, $bookingIds, $userIds): void {
            foreach ($rows as $row) {
                DB::table('payments')->where('id', $row->id)->update([
                    'customer_id' => $customerIds->get($row->customer_name),
                    'booking_id' => $bookingIds->get($row->booking_no),
                    'agent_id' => $userIds->get($row->agent_name),
                ]);
            }
        });

        DB::table('crm_tasks')->whereNull('customer_id')->orderBy('id')->chunkById(200, function ($rows) use ($customerIds, $leadIds, $userIds): void {
            foreach ($rows as $row) {
                DB::table('crm_tasks')->where('id', $row->id)->update([
                    'customer_id' => $customerIds->get($row->related_to),
                    'lead_id' => $leadIds->get($row->related_to),
                    'assignee_id' => $userIds->get($row->assignee),
                ]);
            }
        });

        DB::table('visa_cases')->whereNull('customer_id')->orderBy('id')->chunkById(200, function ($rows) use ($customerIds): void {
            foreach ($rows as $row) {
                DB::table('visa_cases')->where('id', $row->id)->update([
                    'customer_id' => $customerIds->get($row->customer_name),
                ]);
            }
        });

        DB::table('commissions')->whereNull('user_id')->orderBy('id')->chunkById(200, function ($rows) use ($bookingIds, $userIds): void {
            foreach ($rows as $row) {
                DB::table('commissions')->where('id', $row->id)->update([
                    'user_id' => $userIds->get($row->agent_name),
                    'booking_id' => $bookingIds->get($row->booking_no),
                ]);
            }
        });
    }

    private function addLookupIndexes(): void
    {
        Schema::table('crm_tasks', function (Blueprint $table): void {
            $table->index(['status', 'due_date'], 'crm_tasks_status_due_date_idx');
            $table->index('assignee', 'crm_tasks_assignee_idx');
            $table->index('related_to', 'crm_tasks_related_to_idx');
        });

        Schema::table('airline_quotes', function (Blueprint $table): void {
            $table->index('route', 'airline_quotes_route_idx');
            $table->index('quote_date', 'airline_quotes_quote_date_idx');
            $table->index('availability', 'airline_quotes_availability_idx');
        });

        Schema::table('visa_cases', function (Blueprint $table): void {
            $table->index('customer_name', 'visa_cases_customer_name_idx');
            $table->index('status', 'visa_cases_status_idx');
            $table->index('interview_date', 'visa_cases_interview_date_idx');
        });

        Schema::table('commissions', function (Blueprint $table): void {
            $table->index('agent_name', 'commissions_agent_name_idx');
            $table->index('booking_no', 'commissions_booking_no_idx');
            $table->index(['commission_month', 'status'], 'commissions_month_status_idx');
        });

        Schema::table('customer_documents', function (Blueprint $table): void {
            $table->index(['customer_id', 'document_type'], 'customer_documents_customer_type_idx');
        });

        Schema::table('customer_timeline_events', function (Blueprint $table): void {
            $table->index(['customer_id', 'created_at'], 'timeline_customer_created_idx');
            $table->index(['lead_id', 'created_at'], 'timeline_lead_created_idx');
            $table->index('event_type', 'timeline_event_type_idx');
        });

        Schema::table('audit_logs', function (Blueprint $table): void {
            $table->index(['action', 'created_at'], 'audit_logs_action_created_idx');
            $table->index(['user_id', 'created_at'], 'audit_logs_user_created_idx');
        });

        Schema::table('realtime_notifications', function (Blueprint $table): void {
            $table->index(['user_id', 'read_at'], 'notifications_user_read_idx');
            $table->index(['role', 'read_at'], 'notifications_role_read_idx');
        });
    }

    private function dropRelationshipColumns(): void
    {
        Schema::table('commissions', function (Blueprint $table): void {
            if (Schema::hasColumn('commissions', 'booking_id')) {
                $table->dropConstrainedForeignId('booking_id');
            }

            if (Schema::hasColumn('commissions', 'user_id')) {
                $table->dropConstrainedForeignId('user_id');
            }
        });

        Schema::table('visa_cases', function (Blueprint $table): void {
            if (Schema::hasColumn('visa_cases', 'customer_id')) {
                $table->dropConstrainedForeignId('customer_id');
            }
        });

        Schema::table('crm_tasks', function (Blueprint $table): void {
            foreach (['assignee_id', 'lead_id', 'customer_id'] as $column) {
                if (Schema::hasColumn('crm_tasks', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
        });

        Schema::table('payments', function (Blueprint $table): void {
            foreach (['agent_id', 'booking_id', 'customer_id'] as $column) {
                if (Schema::hasColumn('payments', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
        });

        Schema::table('bookings', function (Blueprint $table): void {
            foreach (['package_id', 'customer_id'] as $column) {
                if (Schema::hasColumn('bookings', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
        });
    }
};
