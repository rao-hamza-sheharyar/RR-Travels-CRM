<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TawafLeadWorkflowController extends Controller
{
    public const STATUSES = [
        'new',
        'assigned',
        'contacted',
        'voicemail',
        'no_answer',
        'pending',
        'follow_up',
        'quote_sent',
        'completed',
        'lost',
    ];

    private function authorizeWorkflow(
        Request $request,
        string $permission
    ): void {
        $user = $request->user();

        abort_unless(
            $user &&
            in_array(
                $user->role,
                ['Super Admin', 'Admin', 'Agent'],
                true
            ) &&
            RbacService::can(
                $user->role,
                'inquiries',
                $permission
            ),
            403
        );

        abort_unless(config('tawaf.enabled'), 503);
    }

    private function eligibleUsers()
    {
        return DB::table('users')
            ->whereIn('role', [
                'Super Admin', 'Admin',
                'Manager', 'Agent'
            ])
            ->whereRaw(
                "LOWER(TRIM(status)) = 'active'"
            );
    }

    public function agents(Request $request): JsonResponse
    {
        $this->authorizeWorkflow($request, 'read');

        abort_unless(
            in_array($request->user()->role, ['Super Admin', 'Admin'], true),
            403
        );

        return response()->json([
            'data' => $this->eligibleUsers()
                ->select('id', 'name', 'role')
                ->orderBy('name')
                ->get(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function activity(
        Request $request,
        int $enquiry
    ): JsonResponse {
        $this->authorizeWorkflow($request, 'read');

        abort_unless(
            DB::table('tawaf_enquiries')
                ->where('id', $enquiry)->exists(),
            404
        );

        if ($request->user()->role === 'Agent') {
            abort_unless(
                DB::table('tawaf_lead_workflows')
                    ->where('enquiry_id', $enquiry)
                    ->where('assigned_user_id', $request->user()->id)
                    ->exists(),
                403
            );
        }

        $rows = DB::table('tawaf_lead_activities as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->where('a.enquiry_id', $enquiry)
            ->select('a.*', 'u.name as actor_name')
            ->orderByDesc('a.id')
            ->paginate(50);

        return response()->json($rows)
            ->header('Cache-Control', 'private, no-store');
    }

    public function action(
        Request $request,
        int $enquiry
    ): JsonResponse {
        $this->authorizeWorkflow($request, 'update');

        $data = $request->validate([
            'action' => [
                'required',
                Rule::in([
                    'status', 'assign', 'note',
                    'follow_up', 'clear_follow_up'
                ]),
            ],
            'status' => [
                'required_if:action,status',
                Rule::in(self::STATUSES),
            ],
            'assigned_user_id' => [
                'present_if:action,assign',
                'nullable', 'integer', 'min:1',
            ],
            'note' => [
                'required_if:action,note',
                'nullable', 'string', 'max:2000',
            ],
            'follow_up_at' => [
                'required_if:action,follow_up',
                'nullable',
                'date_format:Y-m-d H:i:s',
            ],
        ]);

        if (($data['action'] ?? null) === 'assign') {
            abort_unless(
                in_array(
                    $request->user()->role,
                    ['Super Admin', 'Admin'],
                    true
                ),
                403
            );
        }

        $actor = (int) $request->user()->id;
        $isAgent = $request->user()->role === 'Agent';

        return DB::transaction(function () use (
            $data, $enquiry, $actor, $isAgent
        ) {
            $lead = DB::table('tawaf_enquiries')
                ->where('id', $enquiry)
                ->lockForUpdate()
                ->first();

            abort_unless($lead, 404);

            $old = DB::table('tawaf_lead_workflows')
                ->where('enquiry_id', $enquiry)
                ->first();

            if ($isAgent) {
                abort_unless(
                    $old &&
                    (int) $old->assigned_user_id === $actor,
                    403
                );
            }

            $now = now('UTC')->format('Y-m-d H:i:s');

            $state = [
                'workflow_status' =>
                    $old->workflow_status ?? $lead->status,
                'assigned_user_id' =>
                    $old->assigned_user_id ?? null,
                'handled_user_id' =>
                    $old->handled_user_id ?? null,
                'handled_at' =>
                    $old->handled_at ?? null,
                'follow_up_at' =>
                    $old->follow_up_at ?? null,
            ];

            $before = $state;

            switch ($data['action']) {
                case 'status':
                    abort_if(
                        $data['status'] === 'assigned' &&
                        !$state['assigned_user_id'],
                        422,
                        'Assign a staff member first.'
                    );

                    abort_if(
                        $data['status'] === 'follow_up' &&
                        !$state['follow_up_at'],
                        422,
                        'Schedule a follow-up date first.'
                    );

                    $state['workflow_status'] = $data['status'];

                    if (in_array(
                        $data['status'],
                        ['completed', 'lost'],
                        true
                    )) {
                        $state['follow_up_at'] = null;
                    }
                    break;

                case 'assign':
                    $id = $data['assigned_user_id'] ?? null;

                    if ($id !== null) {
                        abort_unless(
                            $this->eligibleUsers()
                                ->where('id', $id)->exists(),
                            422,
                            'Staff member is not eligible.'
                        );
                    }

                    $state['assigned_user_id'] = $id;

                    if (
                        $id !== null &&
                        $state['workflow_status'] === 'new'
                    ) {
                        $state['workflow_status'] = 'assigned';
                    }

                    if (
                        $id === null &&
                        $state['workflow_status'] === 'assigned'
                    ) {
                        $state['workflow_status'] = 'new';
                    }
                    break;

                case 'follow_up':
                    abort_if(
                        $data['follow_up_at'] <= $now,
                        422,
                        'Follow-up must be in the future.'
                    );

                    $state['follow_up_at'] =
                        $data['follow_up_at'];

                    $state['workflow_status'] = 'follow_up';
                    break;

                case 'clear_follow_up':
                    $state['follow_up_at'] = null;

                    if ($state['workflow_status'] === 'follow_up') {
                        $state['workflow_status'] = 'pending';
                    }
                    break;
            }

            $state['handled_user_id'] = $actor;
            $state['handled_at'] = $now;

            DB::table('tawaf_lead_workflows')
                ->updateOrInsert(
                    ['enquiry_id' => $enquiry],
                    array_merge($state, [
                        'created_at' => $old->created_at ?? $now,
                        'updated_at' => $now,
                    ])
                );

            DB::table('tawaf_lead_activities')->insert([
                'enquiry_id' => $enquiry,
                'actor_id' => $actor,
                'action' => $data['action'],
                'changes' => json_encode([
                    'before' => $before,
                    'after' => $state,
                ], JSON_THROW_ON_ERROR),
                'note' => $data['note'] ?? null,
                'created_at' => $now,
            ]);

            return response()->json([
                'success' => true,
                'workflow' => $state,
            ])->header('Cache-Control', 'private, no-store');
        });
    }
}
