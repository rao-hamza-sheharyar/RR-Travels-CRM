<?php

namespace App\Services;

use App\Models\CrmDraft;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class DraftLifecycleService
{
    public const TABLES = [
        'customers' => 'crm_customers', 'bookings' => 'bookings', 'leads' => 'crm_leads',
        'payments' => 'payments', 'booking-receipts' => 'booking_receipts', 'tasks' => 'crm_tasks',
        'booking-payment-rows' => 'booking_payment_rows', 'booking-passengers' => 'booking_passengers',
        'timeline-events' => 'customer_timeline_events', 'packages' => 'travel_packages',
        'airline-quotes' => 'airline_quotes', 'visa-cases' => 'visa_cases', 'commissions' => 'commissions',
    ];

    public function draft(string $resource, int $id, ?int $userId, ?string $reason): CrmDraft
    {
        $this->record($resource, $id);
        $existing = CrmDraft::query()->where('resource_type', $resource)->where('resource_id', $id)->where('lifecycle_status', 'draft')->first();
        if ($existing) return $existing;

        $batch = (string) Str::uuid();
        DB::transaction(function () use ($resource, $id, $userId, $reason, $batch): void {
            foreach ($this->cascadeRecords($resource, $id) as [$type, $recordId]) {
                CrmDraft::query()->firstOrCreate([
                    'resource_type' => $type, 'resource_id' => $recordId, 'lifecycle_status' => 'draft',
                ], [
                    'draft_batch_id' => $batch, 'root_type' => $resource, 'root_id' => $id,
                    'drafted_at' => now(), 'drafted_by' => $userId, 'draft_reason' => $reason,
                ]);
                $this->markRecordArchived($type, $recordId);
            }
        });

        return CrmDraft::query()->where('draft_batch_id', $batch)->where('resource_type', $resource)->where('resource_id', $id)->firstOrFail();
    }

    public function restore(CrmDraft $draft, ?int $userId): void
    {
        $items = CrmDraft::query()->where('draft_batch_id', $draft->draft_batch_id)->where('lifecycle_status', 'draft')->get();
        DB::transaction(function () use ($items, $draft, $userId): void {
            foreach ($items as $item) {
                $this->markRecordActive($item->resource_type, (int) $item->resource_id);
            }

            CrmDraft::query()->where('draft_batch_id', $draft->draft_batch_id)->where('lifecycle_status', 'draft')->update([
            'lifecycle_status' => 'active', 'restored_at' => now(), 'restored_by' => $userId, 'updated_at' => now(),
            ]);
        });
    }

    public function permanentlyDelete(CrmDraft $draft): array
    {
        $items = CrmDraft::query()->where('draft_batch_id', $draft->draft_batch_id)->where('lifecycle_status', 'draft')->get();
        $snapshot = $items->map(fn (CrmDraft $item) => $this->record($item->resource_type, (int) $item->resource_id, false))->filter()->values()->all();
        $order = ['booking-receipts', 'booking-payment-rows', 'booking-passengers', 'payments', 'tasks', 'timeline-events', 'commissions', 'visa-cases', 'bookings', 'leads', 'customers', 'airline-quotes', 'packages'];
        DB::transaction(function () use ($items, $order): void {
            foreach ($order as $type) {
                $ids = $items->where('resource_type', $type)->pluck('resource_id');
                if ($ids->isNotEmpty() && Schema::hasTable(self::TABLES[$type])) DB::table(self::TABLES[$type])->whereIn('id', $ids)->delete();
            }
            CrmDraft::query()->whereIn('id', $items->pluck('id'))->delete();
        });
        return $snapshot;
    }

    public function activeDraftIds(string $resource): Collection
    {
        return CrmDraft::query()->where('resource_type', $resource)->where('lifecycle_status', 'draft')->pluck('resource_id');
    }

    private function cascadeRecords(string $resource, int $id): array
    {
        $records = [[$resource, $id]];
        if ($resource === 'bookings') return array_merge($records, $this->bookingChildren([$id]));
        if ($resource !== 'customers') return $records;

        $customer = $this->record('customers', $id);
        $bookingIds = DB::table('bookings')->where('customer_id', $id)->pluck('id')->map(fn ($value) => (int) $value)->all();
        $records = array_merge($records, array_map(fn ($value) => ['bookings', $value], $bookingIds), $this->bookingChildren($bookingIds));
        foreach (['tasks' => 'crm_tasks', 'timeline-events' => 'customer_timeline_events', 'visa-cases' => 'visa_cases'] as $type => $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'customer_id')) {
                foreach (DB::table($table)->where('customer_id', $id)->pluck('id') as $childId) $records[] = [$type, (int) $childId];
            }
        }
        $leadQuery = DB::table('crm_leads');
        if (Schema::hasColumn('crm_leads', 'customer_id')) {
            $leadQuery->where('customer_id', $id);
        } elseif (empty($customer->email) && empty($customer->phone)) {
            $leadQuery->whereRaw('1 = 0');
        } else {
            $leadQuery->where(function ($query) use ($customer): void {
                if (! empty($customer->email)) $query->where('email', $customer->email);
                if (! empty($customer->phone)) $query->orWhere('phone', $customer->phone);
            });
        }
        foreach ($leadQuery->pluck('id') as $leadId) $records[] = ['leads', (int) $leadId];

        return collect($records)->unique(fn ($item) => $item[0].':'.$item[1])->values()->all();
    }

    private function bookingChildren(array $bookingIds): array
    {
        if ($bookingIds === []) return [];
        $records = [];
        foreach (['payments' => 'payments', 'booking-receipts' => 'booking_receipts', 'commissions' => 'commissions', 'booking-payment-rows' => 'booking_payment_rows', 'booking-passengers' => 'booking_passengers'] as $type => $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'booking_id')) {
                foreach (DB::table($table)->whereIn('booking_id', $bookingIds)->pluck('id') as $id) $records[] = [$type, (int) $id];
            }
        }
        return $records;
    }

    private function markRecordArchived(string $resource, int $id): void
    {
        $table = self::TABLES[$resource] ?? null;
        if (! $table || ! Schema::hasTable($table)) return;

        $updates = ['updated_at' => now()];
        if (Schema::hasColumn($table, 'deleted_at') && $resource === 'bookings') {
            $updates['deleted_at'] = now();
        }
        if (Schema::hasColumn($table, 'archived_at')) {
            $updates['archived_at'] = now();
        }
        if (Schema::hasColumn($table, 'status') && in_array($resource, ['booking-receipts'], true)) {
            $updates['status'] = 'archived';
        }

        if (count($updates) > 1 || array_key_exists('deleted_at', $updates)) {
            DB::table($table)->where('id', $id)->update($updates);
        }
    }

    private function markRecordActive(string $resource, int $id): void
    {
        $table = self::TABLES[$resource] ?? null;
        if (! $table || ! Schema::hasTable($table)) return;

        $updates = ['updated_at' => now()];
        if (Schema::hasColumn($table, 'deleted_at')) {
            $updates['deleted_at'] = null;
        }
        if (Schema::hasColumn($table, 'archived_at')) {
            $updates['archived_at'] = null;
        }
        if (Schema::hasColumn($table, 'status')) {
            $current = strtolower((string) DB::table($table)->where('id', $id)->value('status'));
            if (in_array($current, ['draft', 'deleted', 'archived'], true)) {
                $updates['status'] = $resource === 'booking-receipts' ? 'pending' : 'Inquiry';
            }
        }

        DB::table($table)->where('id', $id)->update($updates);
    }

    private function record(string $resource, int $id, bool $fail = true): ?object
    {
        $table = self::TABLES[$resource] ?? throw new InvalidArgumentException('Unknown draft resource.');
        $record = Schema::hasTable($table) ? DB::table($table)->where('id', $id)->first() : null;
        if ($fail && ! $record) throw new InvalidArgumentException('CRM record not found.');
        return $record;
    }
}
