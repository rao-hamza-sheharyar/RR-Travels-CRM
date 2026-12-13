<?php

namespace App\Http\Controllers;

use App\Services\AttendanceLedgerService;
use App\Services\AttendanceXlsxExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceLedgerController extends Controller
{
    public function monthly(
        Request $request,
        AttendanceLedgerService $ledger
    ): JsonResponse {
        $data =
            $request->validate([
                'month' => [
                    'required',
                    'date_format:Y-m',
                ],

                'user_id' => [
                    'nullable',
                    'integer',
                    'min:1',
                ],
            ]);

        $userId =
            $this->targetUser(
                $request,
                isset(
                    $data['user_id']
                )
                    ? (int) $data[
                        'user_id'
                    ]
                    : null
            );

        return response()->json(
            $ledger->monthly(
                $userId,
                $data['month']
            )
        );
    }

    public function export(
        Request $request,
        AttendanceLedgerService $ledger,
        AttendanceXlsxExportService $xlsx
    ) {
        $data =
            $request->validate([
                'month' => [
                    'required',
                    'date_format:Y-m',
                ],

                'user_id' => [
                    'nullable',
                    'integer',
                    'min:1',
                ],
            ]);

        $userId =
            $this->targetUser(
                $request,
                isset(
                    $data['user_id']
                )
                    ? (int) $data[
                        'user_id'
                    ]
                    : null
            );

        $report =
            $ledger->monthly(
                $userId,
                $data['month']
            );

        $path =
            $xlsx->create(
                $report
            );

        $safeName =
            preg_replace(
                '/[^A-Za-z0-9_-]+/',
                '-',
                $report[
                    'employee'
                ]['name']
            );

        $filename =
            'RR-Travels-Attendance-'
            .$safeName
            .'-'
            .$data['month']
            .'.xlsx';

        return response()
            ->download(
                $path,
                $filename,
                [
                    'Content-Type' =>
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ]
            )
            ->deleteFileAfterSend(
                true
            );
    }

    public function markLeave(
        Request $request
    ): JsonResponse {
        $this->requireAdmin(
            $request
        );

        $data =
            $request->validate([
                'user_id' => [
                    'required',
                    'integer',
                    'exists:users,id',
                ],

                'attendance_date' => [
                    'required',
                    'date_format:Y-m-d',
                ],

                'leave_type' => [
                    'required',
                    Rule::in([
                        'approved_leave',
                        'half_day',
                    ]),
                ],

                'note' => [
                    'nullable',
                    'string',
                    'max:500',
                ],
            ]);

        $now = now();

        DB::table(
            'attendance_leave_days'
        )->updateOrInsert(
            [
                'user_id' =>
                    (int) $data[
                        'user_id'
                    ],

                'attendance_date' =>
                    $data[
                        'attendance_date'
                    ],
            ],
            [
                'leave_type' =>
                    $data[
                        'leave_type'
                    ],

                'note' =>
                    $data['note']
                    ?? null,

                'marked_by' =>
                    (int) $request
                        ->user()
                        ->id,

                'created_at' =>
                    $now,

                'updated_at' =>
                    $now,
            ]
        );

        return response()->json([
            'saved' =>
                true,

            'message' =>
                'Attendance leave status saved.',
        ]);
    }

    public function clearLeave(
        Request $request,
        int $user,
        string $date
    ): JsonResponse {
        $this->requireAdmin(
            $request
        );

        abort_unless(
            preg_match(
                '/^\d{4}-\d{2}-\d{2}$/',
                $date
            ),
            422,
            'Invalid attendance date.'
        );

        DB::table(
            'attendance_leave_days'
        )
            ->where(
                'user_id',
                $user
            )
            ->where(
                'attendance_date',
                $date
            )
            ->delete();

        return response()->json([
            'deleted' => true,
        ]);
    }

    private function targetUser(
        Request $request,
        ?int $requested
    ): int {
        $current =
            $request->user();

        abort_unless(
            $current,
            401
        );

        $role =
            $this->normalizedRole(
                $current->role
            );

        $canInspectOthers =
            in_array(
                $role,
                [
                    'super_admin',
                    'admin',
                ],
                true
            );

        if (! $canInspectOthers) {
            return (int) $current->id;
        }

        $target =
            $requested
            ?: (int) $current->id;

        abort_unless(
            DB::table('users')
                ->where(
                    'id',
                    $target
                )
                ->exists(),
            404,
            'Employee was not found.'
        );

        return $target;
    }

    private function requireAdmin(
        Request $request
    ): void {
        $role =
            $this->normalizedRole(
                $request
                    ->user()
                    ?->role
                ?? ''
            );

        abort_unless(
            in_array(
                $role,
                [
                    'super_admin',
                    'admin',
                ],
                true
            ),
            403,
            'Admin access required.'
        );
    }

    private function normalizedRole(
        mixed $role
    ): string {
        return strtolower(
            str_replace(
                ['-', ' '],
                '_',
                trim(
                    (string) $role
                )
            )
        );
    }
}
