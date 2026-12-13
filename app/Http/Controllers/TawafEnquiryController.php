<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TawafEnquiryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless(
            $user &&
            in_array($user->role, ['Super Admin', 'Admin', 'Agent'], true) &&
            RbacService::can($user->role, 'inquiries', 'read'),
            403
        );

        abort_unless(config('tawaf.enabled'), 503);

        $canManageAll = in_array(
            $user->role,
            ['Super Admin', 'Admin'],
            true
        );

        $statuses = TawafLeadWorkflowController::STATUSES;

        $filters = $request->validate([
            'source' => 'nullable|in:website,meta_ads',
            'sync' => 'nullable|in:pending,retry,synced',
            'status' => [
                'nullable',
                \Illuminate\Validation\Rule::in($statuses),
            ],
            'agent' => [
                'nullable',
                'regex:/^(unassigned|[1-9][0-9]{0,17})$/D',
            ],
            'reference' => [
                'nullable', 'string', 'max:100',
                'regex:/^[A-Za-z0-9-]+$/D',
            ],
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'page' => 'nullable|integer|min:1|max:10000',
        ]);

        if (!empty($filters['from']) && !empty($filters['to'])) {
            abort_if(
                $filters['from'] > $filters['to'],
                422,
                'Invalid date range.'
            );
        }

        $base = DB::table('tawaf_enquiries');

        if (! $canManageAll) {
            $base->whereExists(function ($query) use ($user) {
                $query->selectRaw('1')
                    ->from('tawaf_lead_workflows as own')
                    ->whereColumn(
                        'own.enquiry_id',
                        'tawaf_enquiries.id'
                    )
                    ->where('own.assigned_user_id', $user->id);
            });
        }

        $stats = [
            'total' => (clone $base)->count(),
            'website' => (clone $base)
                ->where('source', 'website')->count(),
            'meta_ads' => (clone $base)
                ->where('source', 'meta_ads')->count(),
            'pending_sync' => (clone $base)
                ->whereIn('sheet_sync_status', ['pending', 'retry'])
                ->count(),
        ];

        $workflow = DB::table('tawaf_enquiries as e')
            ->leftJoin(
                'tawaf_lead_workflows as w',
                'w.enquiry_id', '=', 'e.id'
            );

        if (! $canManageAll) {
            $workflow->where('w.assigned_user_id', $user->id);
        }

        $expression = "COALESCE(w.workflow_status, e.status, 'new')";

        $counts = (clone $workflow)
            ->selectRaw($expression.' as workflow_status, COUNT(*) as total')
            ->groupByRaw($expression)
            ->pluck('total', 'workflow_status');

        $stats['status_counts'] = array_fill_keys($statuses, 0);

        foreach ($counts as $status => $count) {
            if (array_key_exists($status, $stats['status_counts'])) {
                $stats['status_counts'][$status] = (int) $count;
            }
        }

        // TAWAF_STAFF_ASSIGNMENT_COUNTS_V1
        // Counts assignments independently of workflow statuses.
        if ($canManageAll) {
            $stats['assignment_counts'] = (clone $workflow)
                ->whereNotNull('w.assigned_user_id')
                ->select('w.assigned_user_id')
                ->selectRaw('COUNT(DISTINCT e.id) as total')
                ->groupBy('w.assigned_user_id')
                ->pluck('total', 'w.assigned_user_id')
                ->map(fn ($count) => (int) $count)
                ->all();

            $stats['assigned_to_staff_total'] =
                array_sum($stats['assignment_counts']);
        }

        $stats['overdue_followups'] = (clone $workflow)
            ->whereNotNull('w.follow_up_at')
            ->where(
                'w.follow_up_at',
                '<=',
                now('UTC')->format('Y-m-d H:i:s')
            )
            ->whereRaw(
                $expression." NOT IN ('completed', 'lost')"
            )->count();

        $query = clone $workflow;

        foreach ([
            'source' => 'e.source',
            'sync' => 'e.sheet_sync_status',
        ] as $key => $column) {
            if (!empty($filters[$key])) {
                $query->where($column, $filters[$key]);
            }
        }

        if (!empty($filters['status'])) {
            $query->whereRaw(
                $expression.' = ?',
                [$filters['status']]
            );
        }

        if (!empty($filters['agent'])) {
            if ($filters['agent'] === 'unassigned') {
                $query->whereNull('w.assigned_user_id');
            } else {
                $query->where(
                    'w.assigned_user_id', $filters['agent']
                );
            }
        }

        if (!empty($filters['reference'])) {
            $query->where(
                'e.reference', 'like', $filters['reference'].'%'
            );
        }

        if (!empty($filters['from'])) {
            $query->where(
                'e.received_at', '>=',
                $filters['from'].' 00:00:00'
            );
        }

        if (!empty($filters['to'])) {
            $query->where(
                'e.received_at', '<=',
                $filters['to'].' 23:59:59'
            );
        }

        $page = $query
            ->leftJoin('users as assigned', 'assigned.id', '=', 'w.assigned_user_id')
            ->leftJoin('users as handled', 'handled.id', '=', 'w.handled_user_id')
            ->select([
                'e.id',
                'e.reference',
                'e.source',
                'e.enquiry_type',
                'e.name',
                'e.phone',
                'e.email',
                'e.destination',
                'e.details',
                'e.status',
                'e.received_at',
                'e.sheet_sync_status',
                'e.sheet_synced_at',
                'e.sheet_sync_attempts',
                'w.assigned_user_id',
                'w.handled_user_id',
                'w.handled_at',
                'w.follow_up_at',
                'assigned.name as assigned_user_name',
                'handled.name as handled_user_name',
            ])
            ->selectRaw($expression.' as workflow_status')
            ->orderByDesc('e.id')
            ->paginate(
                25, ['*'], 'page',
                (int) ($filters['page'] ?? 1)
            );

        $items = array_map(function ($lead) {
            $details = json_decode($lead->details ?? '{}', true);

            $lead->details = self::decodeMetaTravelDetails(
                $lead->source,
                is_array($details) ? $details : []
            );

            return $lead;
        }, $page->items());

        return response()->json([
            'stats' => $stats,
            'data' => $items,
            'can_assign' => $canManageAll &&
                RbacService::can($user->role, 'inquiries', 'update'),
            'can_update' => RbacService::can(
                $user->role, 'inquiries', 'update'
            ),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    private static function decodeMetaTravelDetails(
        string $source,
        array $details
    ): array {
        if (
            $source !== 'meta_ads' ||
            ($details['form_id'] ?? null) !== '29981659581426798'
        ) {
            return $details;
        }

        $maps = [
            'airport' => [
                'option_1' => 'London Heathrow',
                'option_2' => 'London Gatwick',
                'option_3' => 'Manchester',
                'option_4' => 'Birmingham',
                'option_5' => 'Other / Flexible',
            ],
            'month' => [
                'option_1' => 'January',
                'option_2' => 'February',
                'option_3' => 'March',
                'option_4' => 'April',
                'option_5' => 'May',
                'option_6' => 'June',
                'option_7' => 'July',
                'option_8' => 'August',
                'option_9' => 'September',
                'option_10' => 'October',
                'option_11' => 'November',
                'option_12' => 'December',
                'option_13' => 'Flexible',
            ],
            'travellers' => [
                'option_1' => '1',
                'option_2' => '2',
                'option_3' => '3',
                'option_4' => '4',
                'option_5' => '5 or more',
            ],
            'stay' => [
                'option_1' => '3-star',
                'option_2' => '4-star',
                'option_3' => '5-star',
                'option_4' => 'Flexible',
            ],
        ];

        foreach ($maps as $field => $options) {
            $value = $details[$field] ?? null;

            if (is_string($value) && isset($options[$value])) {
                $details[$field] = $options[$value];
            }
        }

        return $details;
    }
}
