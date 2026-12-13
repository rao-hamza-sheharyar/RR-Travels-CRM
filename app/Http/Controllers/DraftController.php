<?php

namespace App\Http\Controllers;

use App\Models\CrmDraft;
use App\Services\AuditLogger;
use App\Services\DraftLifecycleService;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DraftController extends Controller
{
    public function __construct(private DraftLifecycleService $drafts, private AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, 'drafts', 'read'), 403);
        $rows = CrmDraft::query()->where('lifecycle_status', 'draft')->with('draftedBy')->latest('drafted_at')->get()
            ->map(fn (CrmDraft $draft) => $this->format($draft))->filter()->values();
        return response()->json($rows);
    }

    public function store(Request $request, string $resource, int $id): JsonResponse
    {
        abort_unless(RbacService::can($request->user()?->role, $resource, 'update'), 403);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $draft = $this->drafts->draft($resource, $id, $request->user()?->id, $data['reason'] ?? null);
        $this->audit->log($request, 'resource.moved_to_draft', DraftLifecycleService::TABLES[$resource], $id, null, $draft->toArray());
        return response()->json($this->format($draft), 201);
    }

    public function restore(Request $request, CrmDraft $draft): JsonResponse
    {
        abort_unless(RbacService::normalizeRole($request->user()?->role) === 'Super Admin', 403);
        $this->drafts->restore($draft, $request->user()?->id);
        $this->audit->log($request, 'draft.restored', CrmDraft::class, $draft->id, $draft->toArray(), ['status' => 'active']);
        return response()->json(['restored' => true]);
    }

    public function destroy(Request $request, CrmDraft $draft): JsonResponse
    {
        abort_unless(RbacService::normalizeRole($request->user()?->role) === 'Super Admin', 403);
        $old = $this->drafts->permanentlyDelete($draft);
        $this->audit->log($request, 'draft.permanently_deleted', CrmDraft::class, $draft->id, ['records' => $old], null);
        return response()->json(['deleted' => true]);
    }

    private function format(CrmDraft $draft): ?array
    {
        $table = DraftLifecycleService::TABLES[$draft->resource_type] ?? null;
        $record = $table ? DB::table($table)->where('id', $draft->resource_id)->first() : null;
        if (! $record) return null;
        $record = (array) $record;
        return [
            ...$draft->toArray(), 'type' => $draft->resource_type,
            'status_label' => $this->statusLabel($draft->resource_type),
            'name' => $record['name'] ?? $record['title'] ?? $record['booking_no'] ?? $record['invoice_no'] ?? $record['receipt_no'] ?? ('#'.$draft->resource_id),
            'booking_no' => $record['booking_no'] ?? null,
            'customer' => $record['customer_name'] ?? $record['name'] ?? null,
            'phone' => $record['customer_phone'] ?? $record['phone'] ?? null,
            'drafted_by_name' => $draft->draftedBy?->name,
            'linked_records' => $this->linkedRecords($draft),
        ];
    }

    private function statusLabel(string $resource): string
    {
        return match ($resource) {
            'bookings' => 'Archived Booking',
            'payments', 'booking-payment-rows' => 'Archived Payment',
            'booking-receipts' => 'Archived Invoice',
            'booking-passengers' => 'Archived Passenger',
            default => 'Archived Record',
        };
    }

    private function linkedRecords(CrmDraft $draft): array
    {
        if ($draft->resource_type !== $draft->root_type) {
            return [];
        }

        return CrmDraft::query()
            ->where('draft_batch_id', $draft->draft_batch_id)
            ->where('id', '!=', $draft->id)
            ->orderBy('resource_type')
            ->get()
            ->map(function (CrmDraft $item): ?array {
                $table = DraftLifecycleService::TABLES[$item->resource_type] ?? null;
                $record = $table ? DB::table($table)->where('id', $item->resource_id)->first() : null;
                if (! $record) return null;
                $record = (array) $record;

                return [
                    'id' => $item->id,
                    'type' => $item->resource_type,
                    'status_label' => $this->statusLabel($item->resource_type),
                    'name' => $record['invoice_no'] ?? $record['receipt_no'] ?? $record['method'] ?? $record['first_name'] ?? ('#'.$item->resource_id),
                    'amount' => $record['amount'] ?? $record['total_amount'] ?? null,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
