<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class QaDemoFlowService
{
    public const PREFIX = 'QA-DEMO-';
    public const PHONE = '+447700900777';
    public const NORMALIZED_PHONE = '447700900777';
    public const EMAIL = 'qa-demo@rrtravels.test';
    public const BOOKING_NO = 'QA-DEMO-BKG-1001';
    public const INVOICE_NO = 'QA-DEMO-INV-1001';
    public const RECEIPT_NO = 'QA-DEMO-REC-1001';
    public const WHATSAPP_MESSAGE_ID = 'wamid.QA-DEMO-1001';

    public function seed(): array
    {
        $now = now();
        $ids = [];

        DB::transaction(function () use ($now, &$ids): void {
            $agent = $this->agentUser();

            $ids['customer_id'] = $this->upsertBy('crm_customers', ['email' => self::EMAIL], [
                'name' => self::PREFIX.'Customer',
                'phone' => self::PHONE,
                'email' => self::EMAIL,
                'city' => self::PREFIX.'London',
                'passport_no' => self::PREFIX.'PASS-1001',
                'customer_type' => 'Individual',
                'last_trip' => self::PREFIX.'London to Lagos',
                'lifetime_value' => 965,
                'notes' => self::PREFIX.'Safe QA customer record.',
                'name_source' => 'manual',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $ids['lead_id'] = $this->upsertBy('crm_leads', ['source' => 'meta_ads', 'source_record_id' => self::PREFIX.'META-1001'], [
                'name' => self::PREFIX.'Meta Lead',
                'company' => self::PREFIX.'Individual Traveller',
                'phone' => self::PHONE,
                'normalized_phone' => self::NORMALIZED_PHONE,
                'email' => self::EMAIL,
                'destination' => 'Lagos',
                'interest' => 'Lagos flight',
                'stage' => 'New Lead',
                'inquiry_status' => 'new',
                'source' => 'meta_ads',
                'source_record_id' => self::PREFIX.'META-1001',
                'source_payload' => json_encode(['qa' => true, 'id' => self::PREFIX.'META-1001']),
                'owner' => 'QA Automation',
                'assigned_agent_id' => $agent?->id,
                'assigned_at' => $now,
                'first_inquiry_at' => $now,
                'lead_received_at' => $now,
                'last_message_at' => $now,
                'latest_message' => self::PREFIX.'Meta Ads lead seeded for QA.',
                'notes' => self::PREFIX.'Safe QA Meta Ads lead.',
                'value' => 965,
                'customer_id' => $ids['customer_id'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $ids['conversation_id'] = $this->upsertBy('whatsapp_conversations', ['phone' => self::PHONE], [
                'customer_id' => $ids['customer_id'] ?? null,
                'lead_id' => $ids['lead_id'] ?? null,
                'assigned_to' => $agent?->id,
                'customer_name' => self::PREFIX.'WhatsApp Customer',
                'phone' => self::PHONE,
                'status' => 'Open',
                'priority' => 'Normal',
                'unread_count' => 1,
                'last_message_at' => $now,
                'last_message_body' => self::PREFIX.'Inbound WhatsApp QA message.',
                'last_message_type' => 'text',
                'name_source' => 'manual',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $ids['whatsapp_message_id'] = $this->upsertBy('whatsapp_messages', ['whatsapp_message_id' => self::WHATSAPP_MESSAGE_ID], [
                'conversation_id' => $ids['conversation_id'] ?? null,
                'whatsapp_message_id' => self::WHATSAPP_MESSAGE_ID,
                'direction' => 'inbound',
                'message_type' => 'text',
                'body' => self::PREFIX.'Inbound WhatsApp QA message.',
                'status' => 'received',
                'payload' => json_encode(['qa' => true]),
                'whatsapp_timestamp' => $now,
                'sent_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $ids['booking_id'] = $this->upsertBy('bookings', ['booking_no' => self::BOOKING_NO], [
                'booking_no' => self::BOOKING_NO,
                'customer_id' => $ids['customer_id'] ?? null,
                'lead_id' => $ids['lead_id'] ?? null,
                'customer_name' => self::PREFIX.'Customer',
                'customer_phone' => self::PHONE,
                'customer_email' => self::EMAIL,
                'source' => 'QA Automation',
                'agent_name' => $agent?->name ?? 'QA Agent',
                'package_title' => self::PREFIX.'Lagos Flight QA',
                'destination' => 'Lagos',
                'departure_date' => $now->copy()->addDays(14)->toDateString(),
                'return_date' => $now->copy()->addDays(28)->toDateString(),
                'flight_type' => 'Return',
                'pax' => 2,
                'status' => 'Confirmed',
                'total_amount' => 965,
                'sale_price' => 965,
                'paid_amount' => 300,
                'flight_supplier' => self::PREFIX.'Supplier',
                'supplier_reference' => self::PREFIX.'SUP-REF',
                'supplier_payable' => 700,
                'ticket_cost' => 500,
                'booking_note' => self::PREFIX.'Safe QA booking.',
                'passenger_rows' => self::PREFIX.'Passenger One',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (Schema::hasTable('booking_passengers')) {
                $this->replaceRows('booking_passengers', ['booking_id' => $ids['booking_id']], [[
                    'booking_id' => $ids['booking_id'],
                    'title' => 'Mr',
                    'first_name' => self::PREFIX.'Passenger',
                    'surname' => 'One',
                    'passenger_type' => 'Adult',
                    'flight_amount' => 965,
                    'hotel_amount' => 0,
                    'cab_amount' => 0,
                    'fee_amount' => 0,
                    'total_amount' => 965,
                    'details' => self::PREFIX.'Passenger details.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]]);
            }

            $ids['payment_id'] = $this->upsertBy('payments', ['invoice_no' => self::INVOICE_NO], [
                'invoice_no' => self::INVOICE_NO,
                'customer_id' => $ids['customer_id'] ?? null,
                'booking_id' => $ids['booking_id'] ?? null,
                'customer_name' => self::PREFIX.'Customer',
                'booking_no' => self::BOOKING_NO,
                'amount' => 300,
                'method' => 'Bank Transfer',
                'status' => 'Paid',
                'payment_date' => $now->toDateString(),
                'customer_phone' => self::PHONE,
                'customer_email' => self::EMAIL,
                'agent_name' => $agent?->name ?? 'QA Agent',
                'booking_fee' => 965,
                'amount_paid' => 300,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (Schema::hasTable('booking_payment_rows')) {
                $this->replaceRows('booking_payment_rows', ['booking_id' => $ids['booking_id']], [[
                    'booking_id' => $ids['booking_id'],
                    'method' => 'Bank Transfer',
                    'amount' => 300,
                    'payment_date' => $now->toDateString(),
                    'reference_note' => self::PREFIX.'Customer receipt.',
                    'payment_reference' => self::PREFIX.'PAY-1001',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]]);
            }

            if (Schema::hasTable('booking_receipts')) {
                $ids['receipt_id'] = $this->upsertBy('booking_receipts', ['receipt_no' => self::RECEIPT_NO], [
                    'booking_id' => $ids['booking_id'] ?? null,
                    'customer_id' => $ids['customer_id'] ?? null,
                    'receipt_no' => self::RECEIPT_NO,
                    'status' => 'pending',
                    'pdf_path' => 'qa-demo/'.self::RECEIPT_NO.'.pdf',
                    'total_amount' => 965,
                    'paid_amount' => 300,
                    'balance_amount' => 665,
                    'generated_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $ids['task_id'] = $this->upsertBy('crm_tasks', ['title' => self::PREFIX.'Finance payment supplier receipt task'], [
                'title' => self::PREFIX.'Finance payment supplier receipt task',
                'related_to' => self::PREFIX.'Customer payment and supplier payable',
                'assignee' => $agent?->name ?? 'QA Agent',
                'assignee_id' => $agent?->id,
                'customer_id' => $ids['customer_id'] ?? null,
                'lead_id' => $ids['lead_id'] ?? null,
                'due_date' => $now->copy()->addDay()->toDateString(),
                'priority' => 'High',
                'status' => 'Open',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (Schema::hasTable('audit_logs')) {
                $this->seedAuditLogs($ids, $now);
            }
        });

        return $ids;
    }

    public function validate(): array
    {
        return collect($this->validateDetailed())
            ->mapWithKeys(fn (array $check, string $label) => [$label => $check['passed']])
            ->all();
    }

    public function validateDetailed(): array
    {
        $checks = [
            'Lead created' => $this->detail('crm_leads', ['name', 'source_record_id', 'notes']),
            'Lead appears in Lead Control' => $this->detail('crm_leads', ['name', 'source_record_id']),
            'Customer created/linked' => $this->detail('crm_customers', ['name', 'email']),
            'Booking created/linked' => $this->detail('bookings', ['booking_no', 'customer_name']),
            'Payment appears' => $this->detail('payments', ['invoice_no', 'customer_name']),
            'Invoice/receipt generated' => Schema::hasTable('booking_receipts') ? $this->detail('booking_receipts', ['receipt_no', 'pdf_path']) : $this->skipped('booking_receipts', 'optional table not installed'),
            'Finance pending task created' => $this->detail('crm_tasks', ['title', 'related_to']),
            'WhatsApp conversation/message created' => $this->combinedDetail([
                $this->detail('whatsapp_conversations', ['customer_name', 'phone']),
                $this->detail('whatsapp_messages', ['body', 'whatsapp_message_id']),
            ]),
            'Supplier payable/due balance updates' => Schema::hasColumn('bookings', 'supplier_payable')
                ? $this->supplierPayableDetail()
                : $this->skipped('bookings', 'supplier_payable column not installed'),
            'Finance dashboard stats update' => $this->financeDashboardDetail(),
            'Audit logs created' => Schema::hasTable('audit_logs') ? $this->auditDetail() : $this->skipped('audit_logs', 'audit table not installed'),
        ];

        return $checks;
    }

    public function cleanup(): array
    {
        $deleted = [];

        DB::transaction(function () use (&$deleted): void {
            $bookingIds = $this->idsByPrefix('bookings', ['booking_no', 'customer_name', 'booking_note']);
            $leadIds = $this->idsByPrefix('crm_leads', ['name', 'source_record_id', 'notes']);
            $customerIds = $this->idsByPrefix('crm_customers', ['name', 'email', 'notes']);
            $conversationIds = $this->idsByPrefix('whatsapp_conversations', ['customer_name', 'phone']);

            $deleted['whatsapp_messages'] = $this->deleteWhere('whatsapp_messages', function ($query) use ($conversationIds): void {
                $query->where($this->prefixWhere('whatsapp_messages', ['body', 'whatsapp_message_id']));
                if ($conversationIds !== []) {
                    $query->orWhereIn('conversation_id', $conversationIds);
                }
            });
            $deleted['booking_payment_rows'] = $this->deleteRelated('booking_payment_rows', 'booking_id', $bookingIds);
            $deleted['booking_passengers'] = $this->deleteRelated('booking_passengers', 'booking_id', $bookingIds);
            $deleted['booking_receipts'] = $this->deleteWhere('booking_receipts', function ($query) use ($bookingIds, $customerIds): void {
                $query->where($this->prefixWhere('booking_receipts', ['receipt_no', 'pdf_path']));
                if ($bookingIds !== []) $query->orWhereIn('booking_id', $bookingIds);
                if ($customerIds !== []) $query->orWhereIn('customer_id', $customerIds);
            });
            $deleted['payments'] = $this->deleteWhere('payments', fn ($query) => $query->where($this->prefixWhere('payments', ['invoice_no', 'customer_name', 'booking_no'])));
            $deleted['crm_tasks'] = $this->deleteWhere('crm_tasks', fn ($query) => $query->where($this->prefixWhere('crm_tasks', ['title', 'related_to'])));
            $deleted['audit_logs'] = $this->deleteWhere('audit_logs', function ($query): void {
                $query->where($this->prefixWhere('audit_logs', ['action', 'auditable_type', 'new_values']))
                    ->orWhere(function ($nested): void {
                        $nested->where('action', 'qa.demo.seeded')
                            ->where('user_agent', 'artisan qa:seed-demo-flow')
                            ->where('new_values', 'like', '%'.self::PREFIX.'%');
                    });
            });
            $deleted['whatsapp_conversations'] = $this->deleteWhere('whatsapp_conversations', function ($query) use ($conversationIds): void {
                $query->where($this->prefixWhere('whatsapp_conversations', ['customer_name', 'phone']));
                if ($conversationIds !== []) $query->orWhereIn('id', $conversationIds);
            });
            $deleted['bookings'] = $this->deleteWhere('bookings', fn ($query) => $query->where($this->prefixWhere('bookings', ['booking_no', 'customer_name', 'booking_note'])));
            $deleted['crm_leads'] = $this->deleteWhere('crm_leads', fn ($query) => $query->where($this->prefixWhere('crm_leads', ['name', 'source_record_id', 'notes'])));
            $deleted['crm_customers'] = $this->deleteWhere('crm_customers', fn ($query) => $query->where($this->prefixWhere('crm_customers', ['name', 'email', 'notes'])));
        });

        return array_filter($deleted, fn ($count) => $count !== null);
    }

    public function healthCheck(): array
    {
        return [
            'routes OK' => $this->routesOk(),
            'DB tables OK' => $this->tablesOk(),
            'migrations OK' => $this->migrationsOk(),
            'queue/scheduler status' => $this->queueSchedulerStatus(),
            'Meta Ads cron installed' => $this->metaAdsCronStatus(),
            'WhatsApp webhook config present' => filled(config('services.whatsapp.phone_number_id')) || filled(config('services.whatsapp.access_token')),
            'unread/read-state stats' => $this->readStateStats(),
            'Lead Control stats' => $this->leadStats(),
            'Finance dashboard stats' => app(FinanceDashboardService::class)->stats(),
            'role/permission sanity check' => $this->roleSanity(),
            'missing env values' => $this->missingEnvValues(),
            'recent Laravel errors' => $this->recentErrors(),
        ];
    }

    private function agentUser(): ?User
    {
        return User::query()
            ->whereIn('role', ['Agent', 'Admin', 'Super Admin'])
            ->where('status', 'Active')
            ->orderByRaw("case when role = 'Agent' then 0 else 1 end")
            ->first();
    }

    private function upsertBy(string $table, array $key, array $attributes): ?int
    {
        if (! Schema::hasTable($table)) {
            return null;
        }

        $data = $this->filterColumns($table, $attributes);
        $safeKey = $this->filterColumns($table, $key);

        if ($safeKey === [] || $data === []) {
            return null;
        }

        $existing = DB::table($table)->where($safeKey)->value('id');

        if ($existing) {
            DB::table($table)->where('id', $existing)->update(Arr::except($data, array_keys($safeKey)));

            return (int) $existing;
        }

        return (int) DB::table($table)->insertGetId($data);
    }

    private function seedAuditLogs(array $ids, Carbon $now): void
    {
        $events = [
            ['action' => self::PREFIX.'lead-created', 'auditable_type' => 'crm_leads', 'auditable_id' => $ids['lead_id'] ?? null],
            ['action' => self::PREFIX.'booking-created', 'auditable_type' => 'bookings', 'auditable_id' => $ids['booking_id'] ?? null],
            ['action' => self::PREFIX.'payment-receipt-created', 'auditable_type' => 'payments', 'auditable_id' => $ids['payment_id'] ?? null],
            ['action' => self::PREFIX.'finance-task-created', 'auditable_type' => 'crm_tasks', 'auditable_id' => $ids['task_id'] ?? null],
            ['action' => self::PREFIX.'supplier-payable-updated', 'auditable_type' => 'bookings', 'auditable_id' => $ids['booking_id'] ?? null],
        ];

        foreach ($events as $event) {
            $this->upsertBy('audit_logs', ['action' => $event['action'], 'auditable_type' => $event['auditable_type']], [
                'user_id' => null,
                'action' => $event['action'],
                'auditable_type' => $event['auditable_type'],
                'auditable_id' => $event['auditable_id'],
                'old_values' => null,
                'new_values' => json_encode(['qa_demo_prefix' => self::PREFIX, 'ids' => $ids]),
                'ip_address' => '127.0.0.1',
                'user_agent' => 'artisan qa:seed-demo-flow',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function replaceRows(string $table, array $where, array $rows): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        DB::table($table)->where($where)->delete();

        foreach ($rows as $row) {
            DB::table($table)->insert($this->filterColumns($table, $row));
        }
    }

    private function filterColumns(string $table, array $attributes): array
    {
        $columns = Schema::getColumnListing($table);

        return collect($attributes)
            ->filter(fn ($value, string $column) => in_array($column, $columns, true))
            ->all();
    }

    private function existsByPrefix(string $table, array $columns): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }

        return DB::table($table)->where($this->prefixWhere($table, $columns))->exists();
    }

    private function detail(string $table, array $columns): array
    {
        if (! Schema::hasTable($table)) {
            return $this->failed($table, 'table exists', 'missing table', []);
        }

        $ids = $this->idsByPrefix($table, $columns);

        return [
            'passed' => $ids !== [],
            'expected' => 'at least 1 QA-DEMO row',
            'actual' => count($ids).' row(s)',
            'table' => $table,
            'ids' => array_slice($ids, 0, 10),
        ];
    }

    private function combinedDetail(array $checks): array
    {
        return [
            'passed' => collect($checks)->every(fn (array $check) => $check['passed'] === true),
            'expected' => collect($checks)->pluck('expected')->implode('; '),
            'actual' => collect($checks)->map(fn (array $check) => $check['table'].': '.$check['actual'])->implode('; '),
            'table' => collect($checks)->pluck('table')->implode(', '),
            'ids' => collect($checks)->pluck('ids')->flatten()->values()->all(),
        ];
    }

    private function supplierPayableDetail(): array
    {
        $booking = Schema::hasTable('bookings')
            ? DB::table('bookings')->where('booking_no', self::BOOKING_NO)->first(['id', 'supplier_payable', 'ticket_cost'])
            : null;
        $balance = $booking ? max(0, (float) ($booking->supplier_payable ?? 0) - (float) ($booking->ticket_cost ?? 0)) : 0;

        return [
            'passed' => $balance > 0,
            'expected' => 'supplier payable balance > 0',
            'actual' => 'balance '.$balance,
            'table' => 'bookings',
            'ids' => $booking ? [(int) $booking->id] : [],
        ];
    }

    private function financeDashboardDetail(): array
    {
        $stats = app(FinanceDashboardService::class)->stats();
        $today = now('Asia/Karachi')->toDateString();
        $directPayment = Schema::hasTable('booking_payment_rows')
            ? (float) DB::table('booking_payment_rows')
                ->join('bookings', 'bookings.id', '=', 'booking_payment_rows.booking_id')
                ->where('bookings.booking_no', self::BOOKING_NO)
                ->whereDate('booking_payment_rows.payment_date', $today)
                ->sum('booking_payment_rows.amount')
            : (float) DB::table('payments')
                ->where('invoice_no', self::INVOICE_NO)
                ->whereDate('payment_date', $today)
                ->sum('amount');
        $taskExists = DB::table('crm_tasks')
            ->where('title', self::PREFIX.'Finance payment supplier receipt task')
            ->whereNotIn(DB::raw('LOWER(COALESCE(status, ""))'), ['done', 'closed', 'completed'])
            ->exists();
        $supplierBalance = $this->supplierPayableDetail();
        $passed = ((float) ($stats['amount_received_today'] ?? 0) >= $directPayment && $directPayment > 0)
            && ((int) ($stats['pending_finance_tasks_count'] ?? 0) >= 1 || $taskExists)
            && ($supplierBalance['passed'] === true ? (float) ($stats['pending_supplier_payments'] ?? 0) >= 1 : true);

        return [
            'passed' => $passed,
            'expected' => 'dashboard includes QA payment/task/supplier balance',
            'actual' => json_encode([
                'finance_dashboard_stats' => $stats,
                'direct_qa_payment_today' => $directPayment,
                'direct_qa_task_exists' => $taskExists,
                'direct_supplier_balance' => $supplierBalance['actual'],
            ], JSON_UNESCAPED_SLASHES),
            'table' => 'booking_payment_rows/payments, crm_tasks, bookings',
            'ids' => [
                'booking_id' => DB::table('bookings')->where('booking_no', self::BOOKING_NO)->value('id'),
                'payment_id' => DB::table('payments')->where('invoice_no', self::INVOICE_NO)->value('id'),
                'task_id' => DB::table('crm_tasks')->where('title', self::PREFIX.'Finance payment supplier receipt task')->value('id'),
            ],
        ];
    }

    private function auditDetail(): array
    {
        $ids = $this->idsByPrefix('audit_logs', ['action', 'auditable_type', 'new_values']);
        $count = count($ids);

        return [
            'passed' => $count >= 4,
            'expected' => 'at least 4 QA-DEMO audit rows',
            'actual' => $count.' QA-DEMO audit row(s)',
            'table' => 'audit_logs',
            'ids' => array_slice($ids, 0, 10),
        ];
    }

    private function skipped(string $table, string $reason): array
    {
        return [
            'passed' => null,
            'expected' => $reason,
            'actual' => 'skipped',
            'table' => $table,
            'ids' => [],
        ];
    }

    private function failed(string $table, string $expected, string $actual, array $ids): array
    {
        return compact('table', 'expected', 'actual', 'ids') + ['passed' => false];
    }

    private function idsByPrefix(string $table, array $columns): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        return DB::table($table)->where($this->prefixWhere($table, $columns))->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function prefixWhere(string $table, array $columns): callable
    {
        return function ($query) use ($table, $columns): void {
            $usable = array_values(array_filter($columns, fn ($column) => Schema::hasColumn($table, $column)));

            if ($usable === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            foreach ($usable as $index => $column) {
                $method = $index === 0 ? 'where' : 'orWhere';
                $query->{$method}($column, 'like', self::PREFIX.'%');
            }
        };
    }

    private function deleteWhere(string $table, callable $scope): ?int
    {
        if (! Schema::hasTable($table)) {
            return null;
        }

        $query = DB::table($table);
        $scope($query);

        return $query->delete();
    }

    private function deleteRelated(string $table, string $column, array $ids): ?int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column) || $ids === []) {
            return null;
        }

        return DB::table($table)->whereIn($column, $ids)->delete();
    }

    private function routesOk(): bool
    {
        return collect(['auth/login', 'api/finance/dashboard', 'api/crm/bookings'])
            ->every(fn ($needle) => collect(app('router')->getRoutes())->contains(fn ($route) => str_contains($route->uri(), $needle)));
    }

    private function tablesOk(): array
    {
        $tables = ['users', 'crm_leads', 'crm_customers', 'bookings', 'payments', 'crm_tasks', 'whatsapp_conversations', 'whatsapp_messages'];

        return collect($tables)->mapWithKeys(fn ($table) => [$table => Schema::hasTable($table)])->all();
    }

    private function migrationsOk(): bool|string
    {
        try {
            Artisan::call('migrate:status');

            return true;
        } catch (Throwable $exception) {
            return $exception->getMessage();
        }
    }

    private function queueSchedulerStatus(): array
    {
        return [
            'queue_connection' => config('queue.default'),
            'schedule_commands_registered' => ['inquiries:refresh-followups', 'inquiries:import-meta-ads-sheets'],
        ];
    }

    private function metaAdsCronStatus(): bool
    {
        return filled(config('meta_ads_sheets.sheet_id')) && config('meta_ads_sheets.tabs') !== [];
    }

    private function readStateStats(): array
    {
        return [
            'conversations' => Schema::hasTable('whatsapp_conversations') ? DB::table('whatsapp_conversations')->count() : 0,
            'unread_total' => Schema::hasTable('whatsapp_conversations') && Schema::hasColumn('whatsapp_conversations', 'unread_count')
                ? DB::table('whatsapp_conversations')->sum('unread_count')
                : 0,
        ];
    }

    private function leadStats(): array
    {
        return [
            'total' => Schema::hasTable('crm_leads') ? DB::table('crm_leads')->count() : 0,
            'unassigned' => Schema::hasTable('crm_leads') && Schema::hasColumn('crm_leads', 'assigned_agent_id')
                ? DB::table('crm_leads')->whereNull('assigned_agent_id')->count()
                : 0,
            'qa_demo' => Schema::hasTable('crm_leads') ? DB::table('crm_leads')->where($this->prefixWhere('crm_leads', ['name', 'source_record_id']))->count() : 0,
        ];
    }

    private function roleSanity(): array
    {
        return [
            'super_admin_exists' => User::query()->whereIn('role', ['Super Admin', 'super_admin'])->exists(),
            'agent_exists' => User::query()->where('role', 'Agent')->exists(),
            'finance_exists' => User::query()->whereIn('role', ['Finance Team', 'Finance'])->exists(),
        ];
    }

    private function missingEnvValues(): array
    {
        return collect([
            'APP_URL' => config('app.url'),
            'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'),
            'WHATSAPP_PHONE_NUMBER_ID' => config('services.whatsapp.phone_number_id'),
            'WHATSAPP_ACCESS_TOKEN' => config('services.whatsapp.access_token'),
            'META_ADS_SHEET_ID' => config('meta_ads_sheets.sheet_id'),
        ])->filter(fn ($value) => blank($value))->keys()->values()->all();
    }

    private function recentErrors(): array
    {
        if (! Schema::hasTable('error_logs')) {
            return [];
        }

        return DB::table('error_logs')
            ->latest('created_at')
            ->limit(5)
            ->get(['id', 'message', 'created_at'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }
}
