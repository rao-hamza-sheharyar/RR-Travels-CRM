<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SeedPortfolioDemoInstance extends Command
{
    protected $signature = 'portfolio:seed-demo-instance {--force : Allow seeding even when PORTFOLIO_DEMO_MODE is not enabled}';

    protected $description = 'Seed a safe portfolio/staging CRM with fake users, leads, bookings, invoices, e-sign and WhatsApp demo data.';

    public function handle(): int
    {
        if (! config('portfolio.demo_mode') && ! $this->option('force')) {
            $this->error('Refusing to seed demo data because PORTFOLIO_DEMO_MODE is not true.');
            $this->line('Use a separate demo database and set PORTFOLIO_DEMO_MODE=true.');

            return self::FAILURE;
        }

        $now = now();
        $password = 'DemoCRM@2026!';

        $superAdminId = $this->upsert('users', ['email' => 'demo.superadmin@rrtravels.demo'], [
            'name' => 'Demo Super Admin',
            'email' => 'demo.superadmin@rrtravels.demo',
            'password' => Hash::make($password),
            'role' => 'Super Admin',
            'subscription' => 'active',
            'status' => 'Active',
            'must_change_password' => false,
            'password_changed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $agentId = $this->upsert('users', ['email' => 'demo.agent@rrtravels.demo'], [
            'name' => 'Demo Agent',
            'email' => 'demo.agent@rrtravels.demo',
            'password' => Hash::make($password),
            'role' => 'Agent',
            'subscription' => 'active',
            'status' => 'Active',
            'must_change_password' => false,
            'password_changed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $financeId = $this->upsert('users', ['email' => 'demo.finance@rrtravels.demo'], [
            'name' => 'Demo Finance',
            'email' => 'demo.finance@rrtravels.demo',
            'password' => Hash::make($password),
            'role' => 'Finance Team',
            'subscription' => 'active',
            'status' => 'Active',
            'must_change_password' => false,
            'password_changed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $customerId = $this->upsert('crm_customers', ['email' => 'maya.demo@example.com'], [
            'name' => 'Maya Williams',
            'email' => 'maya.demo@example.com',
            'phone' => '+44 7700 900111',
            'status' => 'Active',
            'notes' => 'Portfolio demo customer. No real customer data.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $leadId = $this->upsert('crm_leads', ['source_record_id' => 'portfolio-demo-meta-001'], [
            'name' => 'Maya Williams',
            'phone' => '+44 7700 900111',
            'normalized_phone' => '447700900111',
            'email' => 'maya.demo@example.com',
            'source' => 'meta_ads',
            'source_record_id' => 'portfolio-demo-meta-001',
            'destination' => 'Dubai',
            'interest' => 'Family holiday package',
            'latest_message' => 'Looking for Dubai flights and hotel for two adults and one child.',
            'first_message' => 'Looking for Dubai flights and hotel for two adults and one child.',
            'first_inquiry_at' => $now->copy()->subHours(2),
            'lead_received_at' => $now->copy()->subHours(2),
            'last_message_at' => $now->copy()->subMinutes(25),
            'assigned_agent_id' => $agentId,
            'owner' => 'Demo Agent',
            'stage' => 'New Lead',
            'inquiry_status' => 'assigned',
            'value' => 1250,
            'customer_id' => $customerId,
            'notes' => 'Portfolio demo lead. Safe synthetic data only.',
            'created_at' => $now->copy()->subHours(2),
            'updated_at' => $now,
        ]);

        $conversationId = $this->upsert('whatsapp_conversations', ['phone' => '+44 7700 900111'], [
            'customer_id' => $customerId,
            'lead_id' => $leadId,
            'assigned_to' => $agentId,
            'customer_name' => 'Maya Williams',
            'phone' => '+44 7700 900111',
            'status' => 'Open',
            'priority' => 'High',
            'unread_count' => 1,
            'last_message_at' => $now->copy()->subMinutes(25),
            'created_at' => $now->copy()->subHours(2),
            'updated_at' => $now,
        ]);

        $this->upsert('whatsapp_messages', ['whatsapp_message_id' => 'wamid.portfolio.demo.001'], [
            'conversation_id' => $conversationId,
            'whatsapp_message_id' => 'wamid.portfolio.demo.001',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Hi, can you send options for Dubai next month?',
            'status' => 'received',
            'customer_number' => '+44 7700 900111',
            'whatsapp_timestamp' => $now->copy()->subMinutes(40),
            'created_at' => $now->copy()->subMinutes(39),
            'updated_at' => $now->copy()->subMinutes(39),
        ]);

        $this->upsert('whatsapp_messages', ['whatsapp_message_id' => 'wamid.portfolio.demo.002'], [
            'conversation_id' => $conversationId,
            'whatsapp_message_id' => 'wamid.portfolio.demo.002',
            'direction' => 'outbound_admin',
            'message_type' => 'text',
            'body' => 'Thanks Maya, I will share Dubai flight and hotel options shortly.',
            'status' => 'sent',
            'created_by' => $agentId,
            'sent_by_name' => 'Demo Agent',
            'sent_at' => $now->copy()->subMinutes(25),
            'created_at' => $now->copy()->subMinutes(25),
            'updated_at' => $now->copy()->subMinutes(25),
        ]);

        $bookingId = $this->upsert('bookings', ['booking_no' => 'DEMO-1001'], [
            'booking_no' => 'DEMO-1001',
            'customer_id' => $customerId,
            'lead_id' => $leadId,
            'customer_name' => 'Maya Williams',
            'customer_email' => 'maya.demo@example.com',
            'customer_phone' => '+44 7700 900111',
            'agent_name' => 'Demo Agent',
            'services' => 'Flight, Hotel',
            'booking_date' => $now->toDateString(),
            'departure_date' => $now->copy()->addWeeks(3)->toDateString(),
            'return_date' => $now->copy()->addWeeks(4)->toDateString(),
            'origin_airport' => 'London',
            'destination_airport' => 'Dubai',
            'airline' => 'Demo Airways',
            'status' => 'Confirmed',
            'total_amount' => 1250,
            'paid_amount' => 500,
            'sale_price' => 1250,
            'notes' => 'Portfolio demo booking. No live booking data.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->upsert('booking_passengers', ['booking_id' => $bookingId, 'first_name' => 'Maya'], [
            'booking_id' => $bookingId,
            'title' => 'Ms',
            'first_name' => 'Maya',
            'surname' => 'Williams',
            'passenger_type' => 'Adult',
            'flight_amount' => 650,
            'hotel_amount' => 600,
            'total_amount' => 1250,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $paymentId = $this->upsert('payments', ['invoice_no' => 'DEMO-INV-1001'], [
            'booking_id' => $bookingId,
            'booking_no' => 'DEMO-1001',
            'customer_id' => $customerId,
            'customer_name' => 'Maya Williams',
            'invoice_no' => 'DEMO-INV-1001',
            'amount' => 500,
            'status' => 'Paid',
            'method' => 'Stripe Test',
            'payment_date' => $now->toDateString(),
            'notes' => 'Demo payment only. Stripe live keys disabled.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->upsert('payment_link_requests', ['request_no' => 'DEMO-PLR-1001'], [
            'request_no' => 'DEMO-PLR-1001',
            'booking_id' => $bookingId,
            'booking_no' => 'DEMO-1001',
            'agent_id' => $agentId,
            'customer_name' => 'Maya Williams',
            'customer_email' => 'maya.demo@example.com',
            'amount' => 500,
            'currency' => 'GBP',
            'installment_label' => 'Deposit',
            'status' => 'paid',
            'payment_url' => 'https://checkout.stripe.com/c/pay/demo-link-not-live',
            'stripe_checkout_session_id' => 'cs_test_portfolio_demo',
            'gross_amount' => 500,
            'stripe_fee' => 12.30,
            'net_amount' => 487.70,
            'paid_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->upsert('esign_documents', ['token' => 'portfolio-demo-token'], [
            'booking_id' => $bookingId,
            'customer_id' => $customerId,
            'document_type' => 'booking_confirmation',
            'recipient_name' => 'Maya Williams',
            'recipient_email' => 'maya.demo@example.com',
            'status' => 'signed',
            'provider' => 'internal',
            'token' => 'portfolio-demo-token',
            'sent_by' => $superAdminId,
            'sent_at' => $now->copy()->subHour(),
            'completed_at' => $now->copy()->subMinutes(20),
            'created_at' => $now->copy()->subHour(),
            'updated_at' => $now,
        ]);

        $this->info('Portfolio demo instance seeded successfully.');
        $this->line('Demo Super Admin: demo.superadmin@rrtravels.demo / '.$password);
        $this->line('Demo Agent: demo.agent@rrtravels.demo / '.$password);
        $this->line('Demo Finance: demo.finance@rrtravels.demo / '.$password);
        $this->warn('Use this only on demo.crmrrtravels.co.uk with a separate demo database.');

        return self::SUCCESS;
    }

    private function upsert(string $table, array $identity, array $payload): ?int
    {
        if (! Schema::hasTable($table)) {
            return null;
        }

        $columns = Schema::getColumnListing($table);
        $identity = array_intersect_key($identity, array_flip($columns));
        $payload = array_intersect_key($payload, array_flip($columns));

        if ($identity === []) {
            $identity = ['id' => $payload['id'] ?? null];
        }

        $query = DB::table($table);
        foreach ($identity as $column => $value) {
            $query->where($column, $value);
        }

        $existingId = $query->value('id');
        if ($existingId) {
            DB::table($table)->where('id', $existingId)->update(array_diff_key($payload, ['created_at' => true]));

            return (int) $existingId;
        }

        return (int) DB::table($table)->insertGetId($identity + $payload);
    }
}

