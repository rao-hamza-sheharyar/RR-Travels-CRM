<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_leads', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('company')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('destination');
            $table->string('stage')->default('New Lead');
            $table->string('source')->nullable();
            $table->string('owner')->nullable();
            $table->date('travel_date')->nullable();
            $table->unsignedInteger('value')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('crm_customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('city')->nullable();
            $table->string('passport_no')->nullable();
            $table->string('customer_type')->default('Individual');
            $table->string('last_trip')->nullable();
            $table->unsignedInteger('lifetime_value')->default(0);
            $table->timestamps();
        });

        Schema::create('travel_packages', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('destination');
            $table->string('duration');
            $table->unsignedInteger('price')->default(0);
            $table->string('status')->default('Active');
            $table->text('includes')->nullable();
            $table->timestamps();
        });

        Schema::create('bookings', function (Blueprint $table): void {
            $table->id();
            $table->string('booking_no')->unique();
            $table->string('customer_name');
            $table->string('package_title');
            $table->string('destination');
            $table->date('departure_date');
            $table->unsignedSmallInteger('pax')->default(1);
            $table->string('status')->default('Inquiry');
            $table->unsignedInteger('total_amount')->default(0);
            $table->unsignedInteger('paid_amount')->default(0);
            $table->timestamps();
        });

        Schema::create('crm_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('related_to')->nullable();
            $table->string('assignee')->nullable();
            $table->date('due_date');
            $table->string('priority')->default('Medium');
            $table->string('status')->default('Open');
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->string('invoice_no')->unique();
            $table->string('customer_name');
            $table->string('booking_no')->nullable();
            $table->unsignedInteger('amount')->default(0);
            $table->string('method')->default('Bank');
            $table->string('status')->default('Pending');
            $table->date('payment_date');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('crm_tasks');
        Schema::dropIfExists('bookings');
        Schema::dropIfExists('travel_packages');
        Schema::dropIfExists('crm_customers');
        Schema::dropIfExists('crm_leads');
    }
};
