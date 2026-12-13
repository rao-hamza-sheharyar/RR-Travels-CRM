<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CleanupDemoCrmDataCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_reports_demo_matches_without_mutating_data(): void
    {
        $this->seedDemoCrmRecords();

        $this->artisan('crm:cleanup-demo-data', ['--dry-run' => true])
            ->expectsOutputToContain('Production-safe CRM cleanup plan')
            ->expectsOutputToContain('crm_leads')
            ->expectsOutputToContain('crm_customers')
            ->expectsOutputToContain('Dry run complete. No production data was changed.')
            ->assertSuccessful();

        $this->assertDatabaseCount('crm_leads', 2);
        $this->assertDatabaseCount('crm_customers', 2);
        $this->assertDatabaseCount('whatsapp_conversations', 1);
        $this->assertDatabaseCount('whatsapp_messages', 1);
    }

    public function test_apply_removes_demo_crm_records_but_keeps_real_users_and_whatsapp_records(): void
    {
        $owner = User::factory()->create([
            'name' => 'Rao Rashid Hameed',
            'email' => 'owner@rrtravels.co.uk',
            'role' => 'Super Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $this->seedDemoCrmRecords();

        $this->artisan('crm:cleanup-demo-data', ['--apply' => true])
            ->expectsConfirmation('Apply this cleanup plan to production CRM data?', 'yes')
            ->expectsOutputToContain('Cleanup applied successfully.')
            ->assertSuccessful();

        $this->assertDatabaseMissing('crm_leads', ['name' => 'Demo Lead']);
        $this->assertDatabaseMissing('crm_customers', ['name' => 'Webhook Test Customer']);
        $this->assertDatabaseMissing('travel_packages', ['title' => 'Demo Morocco Package']);
        $this->assertDatabaseMissing('bookings', ['booking_no' => 'DEMO-BOOK-001']);
        $this->assertDatabaseMissing('payments', ['invoice_no' => 'INV-DEMO-001']);
        $this->assertDatabaseMissing('crm_tasks', ['title' => 'Demo task']);
        $this->assertDatabaseMissing('airline_quotes', ['airline' => 'Demo Air']);
        $this->assertDatabaseMissing('visa_cases', ['customer_name' => 'Webhook Test Customer']);
        $this->assertDatabaseMissing('commissions', ['agent_name' => 'Demo Agent']);
        $this->assertDatabaseMissing('customer_timeline_events', ['title' => 'Demo timeline']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'demo.created']);

        $this->assertDatabaseHas('users', ['id' => $owner->id, 'email' => 'owner@rrtravels.co.uk']);
        $this->assertDatabaseCount('whatsapp_conversations', 1);
        $this->assertDatabaseCount('whatsapp_messages', 1);
        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
    }

    public function test_apply_creates_agent_only_when_email_is_supplied_and_skips_conflicting_email_mapping(): void
    {
        User::factory()->create([
            'name' => 'Existing Admin',
            'email' => 'admin@rrtravels.co.uk',
            'role' => 'Admin',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        User::factory()->create([
            'name' => 'Different Person',
            'email' => 'conflict@rrtravels.co.uk',
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
        ]);

        $this->artisan('crm:cleanup-demo-data', [
            '--apply' => true,
            '--force' => true,
            '--agent' => [
                'John|john@rrtravels.co.uk|+447700111111',
                'Sam|conflict@rrtravels.co.uk|+447700222222',
            ],
        ])
            ->expectsOutputToContain('Cleanup applied successfully.')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'name' => 'John',
            'email' => 'john@rrtravels.co.uk',
            'phone' => '+447700111111',
            'role' => 'Agent',
        ]);

        $this->assertDatabaseMissing('users', [
            'name' => 'Sam',
            'email' => 'conflict@rrtravels.co.uk',
        ]);

        $this->assertSame(1, User::query()->where('role', 'Agent')->where('email', 'john@rrtravels.co.uk')->count());
        $this->assertSame(0, User::query()->where('name', 'Zara')->count());
    }

    private function seedDemoCrmRecords(): void
    {
        $leadId = DB::table('crm_leads')->insertGetId([
            'name' => 'Demo Lead',
            'company' => 'Sample Travel',
            'phone' => '+1 555 650 9764',
            'email' => 'demo.lead@example.com',
            'destination' => 'Casablanca',
            'stage' => 'New Lead',
            'source' => 'demo source',
            'owner' => 'Demo Owner',
            'travel_date' => '2026-07-12',
            'value' => 500,
            'notes' => 'demo notes',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('crm_leads')->insert([
            'name' => 'Real Lead',
            'destination' => 'Jeddah',
            'stage' => 'New Lead',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $customerId = DB::table('crm_customers')->insertGetId([
            'name' => 'Webhook Test Customer',
            'phone' => '+447700900111',
            'email' => 'webhook@example.com',
            'city' => 'Demo City',
            'passport_no' => 'AA123456',
            'customer_type' => 'Individual',
            'last_trip' => 'Demo Trip',
            'lifetime_value' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('crm_customers')->insert([
            'name' => 'Real Customer',
            'phone' => '+923001234567',
            'email' => 'real.customer@rrtravels.co.uk',
            'customer_type' => 'Individual',
            'lifetime_value' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $packageId = DB::table('travel_packages')->insertGetId([
            'title' => 'Demo Morocco Package',
            'destination' => 'Casablanca',
            'duration' => '5 Days',
            'price' => 2000,
            'status' => 'Active',
            'includes' => 'sample hotel',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bookingId = DB::table('bookings')->insertGetId([
            'customer_id' => $customerId,
            'package_id' => $packageId,
            'booking_no' => 'DEMO-BOOK-001',
            'customer_name' => 'Webhook Test Customer',
            'package_title' => 'Demo Morocco Package',
            'destination' => 'Casablanca',
            'departure_date' => '2026-07-12',
            'pax' => 2,
            'status' => 'Inquiry',
            'total_amount' => 2000,
            'paid_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('crm_tasks')->insert([
            'customer_id' => $customerId,
            'lead_id' => $leadId,
            'title' => 'Demo task',
            'related_to' => 'Webhook Test Customer',
            'assignee' => 'Demo Agent',
            'due_date' => '2026-07-01',
            'priority' => 'Medium',
            'status' => 'Open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('payments')->insert([
            'customer_id' => $customerId,
            'booking_id' => $bookingId,
            'invoice_no' => 'INV-DEMO-001',
            'customer_name' => 'Webhook Test Customer',
            'booking_no' => 'DEMO-BOOK-001',
            'amount' => 1500,
            'method' => 'Bank',
            'status' => 'Pending',
            'payment_date' => '2026-07-02',
            'customer_phone' => '+447700900111',
            'customer_email' => 'webhook@example.com',
            'agent_name' => 'Demo Agent',
            'passenger_rows' => '1. Demo Passenger',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('airline_quotes')->insert([
            'airline' => 'Demo Air',
            'route' => 'LON-CMN',
            'price' => 350,
            'quote_date' => '2026-07-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('visa_cases')->insert([
            'customer_id' => $customerId,
            'customer_name' => 'Webhook Test Customer',
            'documents' => 'sample docs',
            'status' => 'Documents Pending',
            'notes' => 'demo notes',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('commissions')->insert([
            'booking_id' => $bookingId,
            'agent_name' => 'Demo Agent',
            'booking_no' => 'DEMO-BOOK-001',
            'agent_commission' => 100,
            'booking_commission' => 50,
            'monthly_earnings' => 150,
            'incentives' => 0,
            'commission_month' => '2026-07',
            'status' => 'Pending',
            'notes' => 'demo commission',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('customer_timeline_events')->insert([
            'customer_id' => $customerId,
            'lead_id' => $leadId,
            'event_type' => 'note',
            'title' => 'Demo timeline',
            'description' => 'sample timeline',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('audit_logs')->insert([
            'action' => 'demo.created',
            'auditable_type' => 'crm_leads',
            'auditable_id' => $leadId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $conversationId = DB::table('whatsapp_conversations')->insertGetId([
            'customer_name' => 'Real WhatsApp Customer',
            'phone' => '+923009998887',
            'status' => 'Open',
            'priority' => 'Normal',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('whatsapp_messages')->insert([
            'conversation_id' => $conversationId,
            'whatsapp_message_id' => 'wamid.real.001',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Real WhatsApp message',
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('whatsapp_webhook_events')->insert([
            'event_type' => 'webhook_post',
            'status' => 'received',
            'payload' => json_encode(['real' => true]),
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
