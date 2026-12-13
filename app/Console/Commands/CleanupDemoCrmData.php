<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CleanupDemoCrmData extends Command
{
    protected $signature = 'crm:cleanup-demo-data
        {--dry-run : Show what would be deleted or created without changing production data}
        {--apply : Apply the cleanup plan}
        {--force : Skip confirmation in apply mode}
        {--agent=* : Agent definition as "Name|email|phone(optional)|title(optional)"}';

    protected $description = 'Safely remove obvious demo CRM data and prepare real RR Travels agents.';

    private const AGENT_MANIFEST = [
        ['name' => 'John', 'title' => 'Senior Agent'],
        ['name' => 'Sam', 'title' => 'Agent'],
        ['name' => 'Zara', 'title' => 'Agent'],
        ['name' => 'Jenny', 'title' => 'New Agent'],
        ['name' => 'Peter', 'title' => 'New Agent'],
        ['name' => 'Harry', 'title' => 'New Agent'],
    ];

    private const GENERIC_TEXT_MARKERS = [
        'demo',
        'sample',
        'dummy',
        'webhook',
    ];

    private const EXACT_TEXT_MATCHES = [
        'webhook test customer',
        'test user name',
    ];

    private const DEMO_EMAIL_FRAGMENTS = [
        '@example.com',
        '@example.org',
        '@test.com',
        'demo@',
        'sample@',
        'dummy@',
        'test@',
        'webhook@',
    ];

    private const DEMO_PHONE_DIGITS = [
        '16315551181',
        '447700900111',
        '15556509764',
        '16505551111',
    ];

    private const CRM_TABLES = [
        'crm_leads',
        'crm_customers',
        'travel_packages',
        'bookings',
        'crm_tasks',
        'payments',
        'airline_quotes',
        'visa_cases',
        'commissions',
        'customer_timeline_events',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $apply = (bool) $this->option('apply');

        if (! $dryRun && ! $apply) {
            $this->error('Use --dry-run to inspect changes or --apply to execute them.');

            return self::INVALID;
        }

        $plan = $this->buildDeletionPlan();
        $agentPlan = $this->buildAgentPlan((array) $this->option('agent'));

        $this->components->info('Production-safe CRM cleanup plan');
        $this->newLine();
        $this->line('Before apply mode, take a database backup.');
        $this->line('Suggested backup command on VPS:');
        $this->line('mysqldump -u "$DB_USERNAME" -p"$DB_PASSWORD" "$DB_DATABASE" > /root/travel-crm-before-demo-cleanup.sql');
        $this->newLine();

        $this->renderDeletionPlan($plan);
        $this->newLine();
        $this->renderAgentPlan($agentPlan);

        if ($dryRun) {
            $this->newLine();
            $this->components->info('Dry run complete. No production data was changed.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Apply this cleanup plan to production CRM data?', false)) {
            $this->warn('Cleanup cancelled. No changes were applied.');

            return self::FAILURE;
        }

        [$deleted, $agentResults] = DB::transaction(function () use ($plan, $agentPlan): array {
            return [
                $this->applyDeletionPlan($plan),
                $this->applyAgentPlan($agentPlan),
            ];
        });

        $this->newLine();
        $this->components->info('Cleanup applied successfully.');
        $this->renderAppliedSummary($deleted, $agentResults);

        return self::SUCCESS;
    }

    private function buildDeletionPlan(): array
    {
        $leadIds = $this->collectDemoIds('crm_leads', ['name', 'company', 'phone', 'email', 'destination', 'source', 'owner', 'notes']);
        $customerIds = $this->collectDemoIds('crm_customers', ['name', 'phone', 'email', 'city', 'passport_no', 'last_trip', 'notes']);
        $packageIds = $this->collectDemoIds('travel_packages', ['title', 'destination', 'duration', 'includes']);

        $bookingIds = $this->collectDemoIds(
            'bookings',
            ['booking_no', 'customer_name', 'package_title', 'destination'],
            function ($query) use ($customerIds, $packageIds): void {
                if ($customerIds->isNotEmpty()) {
                    $query->orWhereIn('customer_id', $customerIds->all())
                        ->orWhereIn('customer_name', DB::table('crm_customers')->whereIn('id', $customerIds->all())->pluck('name')->filter()->all());
                }

                if ($packageIds->isNotEmpty()) {
                    $query->orWhereIn('package_id', $packageIds->all())
                        ->orWhereIn('package_title', DB::table('travel_packages')->whereIn('id', $packageIds->all())->pluck('title')->filter()->all());
                }
            }
        );

        $paymentIds = $this->collectDemoIds(
            'payments',
            [
                'invoice_no',
                'customer_name',
                'booking_no',
                'customer_phone',
                'customer_email',
                'customer_address',
                'customer_city',
                'airline_confirmation',
                'agent_name',
                'departure_airport',
                'destination_airport',
                'airline',
                'passenger_rows',
            ],
            function ($query) use ($customerIds, $bookingIds): void {
                if ($customerIds->isNotEmpty()) {
                    $query->orWhereIn('customer_id', $customerIds->all())
                        ->orWhereIn('customer_name', DB::table('crm_customers')->whereIn('id', $customerIds->all())->pluck('name')->filter()->all());
                }

                if ($bookingIds->isNotEmpty()) {
                    $query->orWhereIn('booking_id', $bookingIds->all())
                        ->orWhereIn('booking_no', DB::table('bookings')->whereIn('id', $bookingIds->all())->pluck('booking_no')->filter()->all());
                }
            }
        );

        $taskIds = $this->collectDemoIds(
            'crm_tasks',
            ['title', 'related_to', 'assignee'],
            function ($query) use ($leadIds, $customerIds): void {
                if ($leadIds->isNotEmpty()) {
                    $query->orWhereIn('lead_id', $leadIds->all());
                }

                if ($customerIds->isNotEmpty()) {
                    $query->orWhereIn('customer_id', $customerIds->all());
                }
            }
        );

        $visaCaseIds = $this->collectDemoIds(
            'visa_cases',
            ['customer_name', 'documents', 'notes'],
            function ($query) use ($customerIds): void {
                if ($customerIds->isNotEmpty()) {
                    $query->orWhereIn('customer_id', $customerIds->all())
                        ->orWhereIn('customer_name', DB::table('crm_customers')->whereIn('id', $customerIds->all())->pluck('name')->filter()->all());
                }
            }
        );

        $commissionIds = $this->collectDemoIds(
            'commissions',
            ['agent_name', 'booking_no', 'commission_month', 'notes'],
            function ($query) use ($bookingIds): void {
                if ($bookingIds->isNotEmpty()) {
                    $query->orWhereIn('booking_id', $bookingIds->all())
                        ->orWhereIn('booking_no', DB::table('bookings')->whereIn('id', $bookingIds->all())->pluck('booking_no')->filter()->all());
                }
            }
        );

        $airlineQuoteIds = $this->collectDemoIds('airline_quotes', ['airline', 'route']);

        $timelineIds = $this->collectDemoIds(
            'customer_timeline_events',
            ['title', 'description'],
            function ($query) use ($leadIds, $customerIds): void {
                if ($leadIds->isNotEmpty()) {
                    $query->orWhereIn('lead_id', $leadIds->all());
                }

                if ($customerIds->isNotEmpty()) {
                    $query->orWhereIn('customer_id', $customerIds->all());
                }
            }
        );

        return [
            'customer_timeline_events' => $this->planTable('customer_timeline_events', $timelineIds, ['title']),
            'crm_tasks' => $this->planTable('crm_tasks', $taskIds, ['title']),
            'payments' => $this->planTable('payments', $paymentIds, ['invoice_no', 'customer_name']),
            'commissions' => $this->planTable('commissions', $commissionIds, ['agent_name', 'booking_no']),
            'visa_cases' => $this->planTable('visa_cases', $visaCaseIds, ['customer_name', 'status']),
            'bookings' => $this->planTable('bookings', $bookingIds, ['booking_no', 'customer_name']),
            'travel_packages' => $this->planTable('travel_packages', $packageIds, ['title', 'destination']),
            'crm_customers' => $this->planTable('crm_customers', $customerIds, ['name', 'email']),
            'crm_leads' => $this->planTable('crm_leads', $leadIds, ['name', 'email']),
            'airline_quotes' => $this->planTable('airline_quotes', $airlineQuoteIds, ['airline', 'route']),
            'audit_logs' => $this->planAuditLogs([
                'crm_leads' => $leadIds,
                'crm_customers' => $customerIds,
                'travel_packages' => $packageIds,
                'bookings' => $bookingIds,
                'crm_tasks' => $taskIds,
                'payments' => $paymentIds,
                'airline_quotes' => $airlineQuoteIds,
                'visa_cases' => $visaCaseIds,
                'commissions' => $commissionIds,
                'customer_timeline_events' => $timelineIds,
            ]),
        ];
    }

    private function buildAgentPlan(array $definitions): array
    {
        $provided = collect($definitions)
            ->map(fn ($value) => $this->parseAgentDefinition((string) $value))
            ->filter()
            ->keyBy(fn (array $agent) => Str::lower($agent['name']));

        return collect(self::AGENT_MANIFEST)
            ->map(function (array $agent) use ($provided): array {
                $key = Str::lower($agent['name']);
                $match = $provided->get($key);
                $existingByName = User::query()->whereRaw('LOWER(name) = ?', [$key])->first();

                return [
                    'name' => $agent['name'],
                    'title' => $agent['title'],
                    'email' => $match['email'] ?? $existingByName?->email,
                    'phone' => $match['phone'] ?? $existingByName?->phone,
                    'existing_user_id' => $existingByName?->id,
                    'will_create_or_update' => filled($match['email'] ?? $existingByName?->email),
                    'status' => filled($match['email'] ?? $existingByName?->email)
                        ? ($existingByName ? 'update' : 'create')
                        : 'pending_email',
                ];
            })
            ->all();
    }

    private function applyDeletionPlan(array $plan): array
    {
        $deleted = [];

        foreach ($plan as $table => $details) {
            $ids = $details['ids'];
            if ($ids === []) {
                $deleted[$table] = 0;
                continue;
            }

            $deleted[$table] = DB::table($table)->whereIn('id', $ids)->delete();
        }

        return $deleted;
    }

    private function applyAgentPlan(array $agentPlan): array
    {
        $results = [];

        foreach ($agentPlan as $agent) {
            if (! $agent['will_create_or_update']) {
                $results[] = [
                    'name' => $agent['name'],
                    'action' => 'pending_email',
                ];
                continue;
            }

            $existingByEmail = User::query()
                ->where('email', $agent['email'])
                ->first();
            $existingByName = User::query()
                ->whereRaw('LOWER(name) = ?', [Str::lower($agent['name'])])
                ->first();

            if ($existingByEmail && (! $existingByName || $existingByEmail->id !== $existingByName->id)) {
                $results[] = [
                    'name' => $agent['name'],
                    'email' => $agent['email'],
                    'action' => 'skipped_email_conflict',
                ];
                continue;
            }

            $temporaryPassword = Str::password(16);

            $user = $existingByEmail ?? $existingByName ?? new User();
            $wasExisting = $user->exists;

            $user->fill([
                'name' => $agent['name'],
                'email' => $agent['email'],
                'phone' => $agent['phone'],
                'password' => Hash::make($temporaryPassword),
                'role' => 'Agent',
                'subscription' => 'active',
                'status' => 'Active',
            ]);
            $user->save();

            $results[] = [
                'name' => $user->name,
                'email' => $user->email,
                'action' => $wasExisting ? 'updated' : 'created',
                'temporary_password' => $temporaryPassword,
            ];
        }

        return $results;
    }

    private function collectDemoIds(string $table, array $columns, ?callable $extra = null): Collection
    {
        $query = DB::table($table)->select('id')->where(function ($inner) use ($columns): void {
            foreach ($columns as $column) {
                $this->applyDemoMatchers($inner, $column);
            }
        });

        if ($extra) {
            $query->orWhere(function ($inner) use ($extra): void {
                $extra($inner);
            });
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->unique()->values();
    }

    private function applyDemoMatchers($query, string $column): void
    {
        foreach (self::GENERIC_TEXT_MARKERS as $marker) {
            $query->orWhereRaw('LOWER(COALESCE('.$column.', \'\')) LIKE ?', ['%'.$marker.'%']);
        }

        foreach (self::EXACT_TEXT_MATCHES as $match) {
            $query->orWhereRaw('LOWER(COALESCE('.$column.', \'\')) = ?', [$match]);
        }

        if (str_contains($column, 'email')) {
            foreach (self::DEMO_EMAIL_FRAGMENTS as $fragment) {
                $query->orWhereRaw('LOWER(COALESCE('.$column.', \'\')) LIKE ?', ['%'.Str::lower($fragment).'%']);
            }
        }

        if (str_contains($column, 'phone')) {
            foreach (self::DEMO_PHONE_DIGITS as $digits) {
                $query->orWhere($column, 'like', '%'.$digits.'%');
            }
        }
    }

    private function planTable(string $table, Collection $ids, array $labelColumns): array
    {
        $samples = $ids->isEmpty()
            ? collect()
            : DB::table($table)
                ->whereIn('id', $ids->all())
                ->limit(10)
                ->get(array_merge(['id'], $labelColumns));

        return [
            'ids' => $ids->all(),
            'count' => $ids->count(),
            'samples' => $samples->map(function ($row) use ($labelColumns): string {
                $label = collect($labelColumns)
                    ->map(fn (string $column) => trim((string) ($row->{$column} ?? '')))
                    ->filter()
                    ->implode(' / ');

                return '#'.$row->id.($label !== '' ? ' - '.$label : '');
            })->all(),
        ];
    }

    private function planAuditLogs(array $resourceIds): array
    {
        $query = DB::table('audit_logs')->select('id');

        $query->where(function ($outer) use ($resourceIds): void {
            foreach ($resourceIds as $table => $ids) {
                if ($ids->isEmpty()) {
                    continue;
                }

                $outer->orWhere(function ($inner) use ($table, $ids): void {
                    $inner->where('auditable_type', $table)
                        ->whereIn('auditable_id', $ids->all());
                });
            }
        });

        $ids = $query->pluck('id')->map(fn ($id) => (int) $id)->unique()->values();

        return $this->planTable('audit_logs', $ids, ['action', 'auditable_type']);
    }

    private function parseAgentDefinition(string $value): ?array
    {
        $parts = array_map(static fn (string $item) => trim($item), explode('|', $value));
        $name = $parts[0] ?? '';
        $email = $parts[1] ?? '';

        if ($name === '') {
            return null;
        }

        return [
            'name' => $name,
            'email' => $email !== '' ? $email : null,
            'phone' => $parts[2] ?? null,
            'title' => $parts[3] ?? null,
        ];
    }

    private function renderDeletionPlan(array $plan): void
    {
        $rows = collect($plan)
            ->map(fn (array $details, string $table) => [$table, (string) $details['count']])
            ->all();

        $this->table(['Table', 'Matched rows'], $rows);

        foreach ($plan as $table => $details) {
            if ($details['count'] === 0) {
                continue;
            }

            $this->line($table.':');
            foreach ($details['samples'] as $sample) {
                $this->line('  - '.$sample);
            }
        }
    }

    private function renderAgentPlan(array $agentPlan): void
    {
        $rows = collect($agentPlan)->map(function (array $agent): array {
            return [
                $agent['name'],
                $agent['title'],
                $agent['email'] ?: 'email required',
                $agent['status'],
            ];
        })->all();

        $this->table(['Agent', 'Title', 'Email', 'Planned action'], $rows);
        $this->line('Use repeated --agent options like "John|john@company.com|+447..." to create or update real login users safely.');
    }

    private function renderAppliedSummary(array $deleted, array $agentResults): void
    {
        $this->table(
            ['Table', 'Deleted'],
            collect($deleted)->map(fn (int $count, string $table) => [$table, (string) $count])->all()
        );

        $rows = collect($agentResults)->map(function (array $agent): array {
            return [
                $agent['name'],
                $agent['action'],
                $agent['email'] ?? '-',
                $agent['temporary_password'] ?? '-',
            ];
        })->all();

        $this->table(['Agent', 'Result', 'Email', 'Temporary password'], $rows);
        $this->warn('Store temporary passwords securely and change them after first login.');
    }
}
