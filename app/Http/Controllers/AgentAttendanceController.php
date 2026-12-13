<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AgentAttendanceController extends Controller
{
    private const UNLOCK_TTL_MINUTES = 5;

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'credential' => [
                'nullable',
                'string',
                'min:32',
                'max:255',
                'required_without:employee_code',
            ],

            'employee_code' => [
                'nullable',
                'string',
                'max:40',
                'regex:/^RR-(?:AG|FN|MT)-\d{4}$/i',
                'required_without:credential',
            ],
        ]);

        $employeeCode =
            strtoupper(
                trim(
                    (string) (
                        $data['employee_code']
                        ?? ''
                    )
                )
            );

        $credential =
            trim(
                (string) (
                    $data['credential']
                    ?? ''
                )
            );

        $cardQuery =
            DB::table('employee_cards as card')
                ->join(
                    'users as user',
                    'user.id',
                    '=',
                    'card.user_id'
                )
                ->where(
                    'card.status',
                    'active'
                );

        if ($employeeCode !== '') {
            $cardQuery->whereRaw(
                'UPPER(TRIM(card.employee_code)) = ?',
                [$employeeCode]
            );
        } else {
            $cardQuery->where(
                'card.credential_hash',
                hash(
                    'sha256',
                    $credential
                )
            );
        }

        $card = $cardQuery
            ->select([
                'card.id as card_id',
                'card.user_id',
                'card.employee_code',
                'card.expires_at',
                'user.name',
                'user.email',
                'user.role',
                'user.status as user_status',
            ])
            ->first();

        if (! $card) {
            return $this->verificationFailed();
        }

        $isAgent =
            strtolower(
                trim((string) $card->role)
            ) === 'agent';

        $attendanceProfile =
            $isAgent
                ? null
                : DB::table(
                    'employee_attendance_profiles'
                )
                    ->where(
                        'user_id',
                        $card->user_id
                    )
                    ->where(
                        'attendance_required',
                        true
                    )
                    ->first();

        if (
            ! $isAgent
            && ! $attendanceProfile
        ) {
            return $this->verificationFailed();
        }

        // SENIOR_MANAGEMENT_ATTENDANCE_VERIFY_V1

        if (
            strtolower(
                trim((string) $card->user_status)
            ) !== 'active'
        ) {
            return $this->verificationFailed();
        }

        if (
            $card->expires_at
            && now()->greaterThan(
                $card->expires_at
            )
        ) {
            return response()->json([
                'verified' => false,
                'code' => 'card_expired',
                'message' =>
                    'Your employee card has expired. Please contact management.',
            ], 422);
        }

        $now = now();

        $unlockToken =
            'RRT-ATT-1.'.Str::random(64);

        $unlockExpiresAt =
            $now->copy()->addMinutes(
                self::UNLOCK_TTL_MINUTES
            );

        DB::transaction(
            function () use (
                $request,
                $card,
                $now,
                $unlockToken,
                $unlockExpiresAt
            ): void {
                DB::table(
                    'agent_login_unlocks'
                )
                    ->where(
                        'user_id',
                        $card->user_id
                    )
                    ->whereNull(
                        'consumed_at'
                    )
                    ->update([
                        'consumed_at' =>
                            $now,

                        'updated_at' =>
                            $now,
                    ]);

                DB::table(
                    'agent_login_unlocks'
                )->insert([
                    'user_id' =>
                        $card->user_id,

                    'employee_card_id' =>
                        $card->card_id,

                    'token_hash' =>
                        hash(
                            'sha256',
                            $unlockToken
                        ),

                    'expires_at' =>
                        $unlockExpiresAt,

                    'consumed_at' =>
                        null,

                    'verification_ip' =>
                        $request->ip(),

                    'user_agent' =>
                        substr(
                            (string) $request->userAgent(),
                            0,
                            2000
                        ),

                    'created_at' =>
                        $now,

                    'updated_at' =>
                        $now,
                ]);
            }
        );

        return response()->json([
            'verified' => true,

            'message' =>
                'ID verified successfully. Enter your CRM password to complete attendance and unlock access.',

            'agent' => [
                'id' =>
                    (int) $card->user_id,

                'name' =>
                    $attendanceProfile
                        ? $attendanceProfile->display_name
                        : $card->name,

                'email' =>
                    $card->email,

                'employee_code' =>
                    $card->employee_code,
            ],

            'login_unlock_token' =>
                $unlockToken,

            'login_unlock_expires_at' =>
                $unlockExpiresAt->toISOString(),

            'login_unlock_ttl_minutes' =>
                self::UNLOCK_TTL_MINUTES,
        ]);
    }

    public function showCard(
        Request $request,
        int $card
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $row = DB::table(
            'employee_cards as cards'
        )
            ->join(
                'users',
                'users.id',
                '=',
                'cards.user_id'
            )
            ->where(
                'cards.id',
                $card
            )
            ->first([
                'cards.id',
                'cards.user_id',
                'cards.employee_code',
                'cards.credential_hash',
                'cards.credential_encrypted',
                'cards.status',
                'cards.issued_at',
                'cards.expires_at',
                'cards.revoked_at',
                'users.email',
            ]);

        abort_unless(
            $row,
            404,
            'Employee card was not found.'
        );

        $employee =
            $this->findAgent(
                (int) $row->user_id
            );

        $expired =
            $row->expires_at
            && now()->greaterThan(
                $row->expires_at
            );

        $credential = null;

        if (
            $row->status === 'active'
            && ! $expired
            && filled(
                $row->credential_encrypted
            )
        ) {
            try {
                $credential =
                    Crypt::decryptString(
                        $row->credential_encrypted
                    );
            } catch (\Throwable) {
                $credential = null;
            }
        }

        abort_unless(
            filled($credential),
            422,
            'The secure employee card credential could not be recovered.'
        );

        $photo =
            $this->employeePhotoPayload(
                (int) $employee->id
            );

        return response()->json([
            'agent' => [
                'id' =>
                    (int) $employee->id,

                'name' =>
                    $employee->name,

                'email' =>
                    $employee->email,

                'role' =>
                    $employee->role,

                'designation' =>
                    $employee->designation,

                'department' =>
                    $employee->department,

                'card_style' =>
                    $employee->card_style,
            ],

            'card' => [
                'id' =>
                    (int) $row->id,

                'employee_code' =>
                    $row->employee_code,

                'status' =>
                    $expired
                        ? 'expired'
                        : $row->status,

                'issued_at' =>
                    $row->issued_at,

                'expires_at' =>
                    $row->expires_at,

                'designation' =>
                    $employee->designation,

                'department' =>
                    $employee->department,

                'card_style' =>
                    $employee->card_style,
            ],

            'qr_credential' =>
                $credential,

            'photo_url' =>
                $photo['approved_url']
                ?? null,
        ]);
    }

    public function myCard(
        Request $request
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            strtolower(
                trim((string) $user?->role)
            ) === 'agent',
            403,
            'Agent access is required.'
        );

        $card = DB::table('employee_cards')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->first();

        $photo =
            $this->employeePhotoPayload(
                (int) $user->id
            );

        if (! $card) {
            return response()->json([
                'card' => null,
                'photo' => $photo,
            ]);
        }

        $expired =
            $card->expires_at
            && now()->greaterThan(
                $card->expires_at
            );

        $credential = null;

        if (
            $card->status === 'active'
            && ! $expired
            && filled(
                $card->credential_encrypted
            )
        ) {
            try {
                $credential =
                    Crypt::decryptString(
                        $card->credential_encrypted
                    );
            } catch (\Throwable) {
                $credential = null;
            }
        }

        $email =
            trim(
                (string) (
                    $user->email ?? ''
                )
            );

        if ($email === '') {
            $first =
                Str::before(
                    trim(
                        (string) $user->name
                    ),
                    ' '
                );

            $local =
                strtolower(
                    preg_replace(
                        '/[^a-z0-9]+/i',
                        '',
                        $first
                    )
                );

            if ($local !== '') {
                $email =
                    $local
                    .'@rrtravels.co.uk';
            }
        }

        return response()->json([
            'card' => [
                'id' =>
                    (int) $card->id,

                'employee_code' =>
                    $card->employee_code,

                'status' =>
                    $expired
                        ? 'expired'
                        : $card->status,

                'issued_at' =>
                    $card->issued_at,

                'expires_at' =>
                    $card->expires_at,

                'designation' =>
                    'Agent',

                'department' =>
                    'Sales',

                'qr_credential' =>
                    $credential,

                'agent' => [
                    'id' =>
                        (int) $user->id,

                    'name' =>
                        $user->name,

                    'email' =>
                        $email,
                ],
            ],

            'photo' => $photo,
        ]);
    }

    public function uploadMyPhoto(
        Request $request
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            strtolower(
                trim((string) $user?->role)
            ) === 'agent',
            403,
            'Agent access is required.'
        );

        $data = $request->validate([
            'photo_data_url' => [
                'required',
                'string',
                'max:4000000',
            ],
        ]);

        $path =
            $this->storeEmployeePhoto(
                (int) $user->id,
                $data['photo_data_url']
            );

        $existing = DB::table(
            'employee_id_photos'
        )
            ->where(
                'user_id',
                $user->id
            )
            ->first();

        if (
            $existing?->pending_path
            && $existing->pending_path
                !== $path
        ) {
            Storage::disk('local')
                ->delete(
                    $existing->pending_path
                );
        }

        $now = now();

        DB::table(
            'employee_id_photos'
        )->updateOrInsert(
            [
                'user_id' =>
                    $user->id,
            ],
            [
                'pending_path' =>
                    $path,

                'status' =>
                    'pending',

                'submitted_at' =>
                    $now,

                'rejected_at' =>
                    null,

                'rejected_by' =>
                    null,

                'rejection_reason' =>
                    null,

                'updated_at' =>
                    $now,

                'created_at' =>
                    $existing?->created_at
                    ?? $now,
            ]
        );

        return response()->json([
            'message' =>
                'Your photo has been submitted for management approval.',

            'photo' =>
                $this->employeePhotoPayload(
                    (int) $user->id
                ),
        ]);
    }

    public function adminUploadPhoto(
        Request $request,
        int $user
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $agent =
            $this->findAgent($user);

        $data = $request->validate([
            'photo_data_url' => [
                'required',
                'string',
                'max:4000000',
            ],
        ]);

        $path =
            $this->storeEmployeePhoto(
                (int) $agent->id,
                $data['photo_data_url']
            );

        $existing = DB::table(
            'employee_id_photos'
        )
            ->where(
                'user_id',
                $agent->id
            )
            ->first();

        $oldApproved =
            $existing?->approved_path;

        $oldPending =
            $existing?->pending_path;

        $now = now();

        DB::table(
            'employee_id_photos'
        )->updateOrInsert(
            [
                'user_id' =>
                    $agent->id,
            ],
            [
                'approved_path' =>
                    $path,

                'pending_path' =>
                    null,

                'status' =>
                    'approved',

                'submitted_at' =>
                    $now,

                'approved_at' =>
                    $now,

                'approved_by' =>
                    $request->user()?->id,

                'rejected_at' =>
                    null,

                'rejected_by' =>
                    null,

                'rejection_reason' =>
                    null,

                'updated_at' =>
                    $now,

                'created_at' =>
                    $existing?->created_at
                    ?? $now,
            ]
        );

        foreach (
            [$oldApproved, $oldPending]
            as $oldPath
        ) {
            if (
                $oldPath
                && $oldPath !== $path
            ) {
                Storage::disk('local')
                    ->delete($oldPath);
            }
        }

        return response()->json([
            'message' =>
                'Employee photo uploaded and approved successfully.',

            'photo' =>
                $this->employeePhotoPayload(
                    (int) $agent->id
                ),
        ]);
    }

    public function approvePhoto(
        Request $request,
        int $user
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $agent =
            $this->findAgent($user);

        $record = DB::table(
            'employee_id_photos'
        )
            ->where(
                'user_id',
                $agent->id
            )
            ->first();

        abort_unless(
            $record
            && $record->pending_path,
            422,
            'There is no pending employee photo to approve.'
        );

        abort_unless(
            Storage::disk('local')
                ->exists(
                    $record->pending_path
                ),
            422,
            'The pending employee photo file is not available.'
        );

        $oldApproved =
            $record->approved_path;

        $newApproved =
            $record->pending_path;

        $now = now();

        DB::table(
            'employee_id_photos'
        )
            ->where(
                'user_id',
                $agent->id
            )
            ->update([
                'approved_path' =>
                    $newApproved,

                'pending_path' =>
                    null,

                'status' =>
                    'approved',

                'approved_at' =>
                    $now,

                'approved_by' =>
                    $request->user()?->id,

                'rejected_at' =>
                    null,

                'rejected_by' =>
                    null,

                'rejection_reason' =>
                    null,

                'updated_at' =>
                    $now,
            ]);

        if (
            $oldApproved
            && $oldApproved
                !== $newApproved
        ) {
            Storage::disk('local')
                ->delete($oldApproved);
        }

        return response()->json([
            'message' =>
                'Employee photo approved successfully.',

            'photo' =>
                $this->employeePhotoPayload(
                    (int) $agent->id
                ),
        ]);
    }

    public function rejectPhoto(
        Request $request,
        int $user
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $agent =
            $this->findAgent($user);

        $data = $request->validate([
            'reason' => [
                'nullable',
                'string',
                'max:500',
            ],
        ]);

        $record = DB::table(
            'employee_id_photos'
        )
            ->where(
                'user_id',
                $agent->id
            )
            ->first();

        abort_unless(
            $record
            && $record->pending_path,
            422,
            'There is no pending employee photo to reject.'
        );

        Storage::disk('local')
            ->delete(
                $record->pending_path
            );

        $now = now();

        DB::table(
            'employee_id_photos'
        )
            ->where(
                'user_id',
                $agent->id
            )
            ->update([
                'pending_path' =>
                    null,

                'status' =>
                    $record->approved_path
                        ? 'approved'
                        : 'rejected',

                'rejected_at' =>
                    $now,

                'rejected_by' =>
                    $request->user()?->id,

                'rejection_reason' =>
                    $data['reason']
                    ?? null,

                'updated_at' =>
                    $now,
            ]);

        return response()->json([
            'message' =>
                'Pending employee photo rejected.',

            'photo' =>
                $this->employeePhotoPayload(
                    (int) $agent->id
                ),
        ]);
    }

    public function photoImage(
        Request $request,
        int $user
    ) {
        $viewer = $request->user();

        $viewerRole =
            strtolower(
                trim(
                    (string) $viewer?->role
                )
            );

        $allowed =
            in_array(
                $viewerRole,
                [
                    'super admin',
                    'admin',
                ],
                true
            )
            || (
                $viewerRole === 'agent'
                && (int) $viewer->id === $user
            );

        abort_unless(
            $allowed,
            403,
            'You cannot view this employee photo.'
        );

        $variant =
            strtolower(
                trim(
                    (string) $request->query(
                        'variant',
                        'approved'
                    )
                )
            );

        abort_unless(
            in_array(
                $variant,
                [
                    'approved',
                    'pending',
                ],
                true
            ),
            422,
            'Invalid employee photo variant.'
        );

        $record = DB::table(
            'employee_id_photos'
        )
            ->where(
                'user_id',
                $user
            )
            ->first();

        abort_unless(
            $record,
            404,
            'Employee photo was not found.'
        );

        $path =
            $variant === 'pending'
                ? $record->pending_path
                : $record->approved_path;

        abort_unless(
            $path
            && Storage::disk('local')
                ->exists($path),
            404,
            'Employee photo file is not available.'
        );

        $mime =
            Storage::disk('local')
                ->mimeType($path)
            ?: 'image/jpeg';

        return response()->file(
            Storage::disk('local')
                ->path($path),
            [
                'Content-Type' =>
                    $mime,

                'Cache-Control' =>
                    'private, no-store, max-age=0',
            ]
        );
    }

    public function agents(
        Request $request
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $employees = collect();

        $agents = DB::table('users')
            // TEAM_LEAD_ATTENDANCE_EMPLOYEE_SCOPE_V3_20261007
            ->whereRaw(
                'LOWER(TRIM(role)) IN (?, ?)',
                [
                    'agent',
                    'team lead',
                ]
            )
            ->get([
                'id',
                'name',
                'email',
                'role',
                'status',
            ]);

        foreach ($agents as $employee) {
            $employee->account_name =
                $employee->name;

            $employee->display_name =
                $employee->name;

            $employee->employee_code =
                sprintf(
                    'RR-AG-%04d',
                    (int) $employee->id
                );

            $employee->designation =
                strtolower(
                    trim(
                        (string) $employee->role
                    )
                ) === 'team lead'
                    ? 'Team Lead'
                    : 'Agent';

            $employee->department =
                'Sales';

            $employee->card_style =
                'agent';

            $employee->attendance_required =
                true;

            $employees->put(
                (int) $employee->id,
                $employee
            );
        }

        $seniorEmployees =
            DB::table(
                'employee_attendance_profiles as profile'
            )
                ->join(
                    'users as user',
                    'user.id',
                    '=',
                    'profile.user_id'
                )
                ->where(
                    'profile.attendance_required',
                    true
                )
                ->get([
                    'user.id',
                    'user.name as account_name',
                    'user.email',
                    'user.role',
                    'user.status',
                    'profile.display_name',
                    'profile.employee_code',
                    'profile.designation',
                    'profile.department',
                    'profile.card_style',
                    'profile.attendance_required',
                ]);

        foreach ($seniorEmployees as $employee) {
            $employee->name =
                $employee->display_name;

            $employees->put(
                (int) $employee->id,
                $employee
            );
        }

        $userIds =
            $employees
                ->keys()
                ->values();

        $cards =
            $userIds->isEmpty()
                ? collect()
                : DB::table('employee_cards')
                    ->whereIn(
                        'user_id',
                        $userIds
                    )
                    ->orderByDesc(
                        'issued_at'
                    )
                    ->orderByDesc('id')
                    ->get()
                    ->groupBy('user_id');

        $rows =
            $employees
                ->values()
                ->sortBy(
                    fn ($employee): string =>
                        strtolower(
                            (string) $employee->name
                        )
                )
                ->values()
                ->map(
                    function ($employee) use ($cards): array {
                        $employeeCards =
                            $cards->get(
                                $employee->id,
                                collect()
                            );

                        $activeCard =
                            $employeeCards->first(
                                fn ($card): bool =>
                                    $card->status
                                    === 'active'
                            );

                        return [
                            'id' =>
                                (int) $employee->id,

                            'name' =>
                                $employee->name,

                            'account_name' =>
                                $employee->account_name
                                ?? $employee->name,

                            'email' =>
                                $employee->email,

                            'role' =>
                                $employee->role,

                            'status' =>
                                $employee->status,

                            'designation' =>
                                $employee->designation,

                            'department' =>
                                $employee->department,

                            'card_style' =>
                                $employee->card_style,

                            'expected_employee_code' =>
                                $employee->employee_code,

                            'employee_code' =>
                                $activeCard?->employee_code
                                ?? $employee->employee_code,

                            'attendance_required' =>
                                (bool) (
                                    $employee
                                        ->attendance_required
                                    ?? true
                                ),

                            'has_card_history' =>
                                $employeeCards
                                    ->isNotEmpty(),

                            'card_history_count' =>
                                $employeeCards->count(),

                            'active_card' =>
                                $activeCard
                                    ? [
                                        'id' =>
                                            (int) $activeCard->id,

                                        'employee_code' =>
                                            $activeCard
                                                ->employee_code,

                                        'status' =>
                                            $activeCard->status,

                                        'issued_at' =>
                                            $activeCard->issued_at,

                                        'expires_at' =>
                                            $activeCard->expires_at,
                                    ]
                                    : null,

                            'cards' =>
                                $employeeCards
                                    ->map(
                                        fn ($card): array => [
                                            'id' =>
                                                (int) $card->id,

                                            'employee_code' =>
                                                $card
                                                    ->employee_code,

                                            'status' =>
                                                $card->status,

                                            'issued_at' =>
                                                $card->issued_at,

                                            'expires_at' =>
                                                $card->expires_at,

                                            'revoked_at' =>
                                                $card->revoked_at,
                                        ]
                                    )
                                    ->values(),

                            'photo' =>
                                $this
                                    ->employeePhotoPayload(
                                        (int) $employee->id
                                    ),
                        ];
                    }
                );

        // ALL_ACTIVE_STAFF_ATTENDANCE_ROSTER_V1_20261007
        $rows =
            $rows
                ->map(
                    function (array $row): array {
                        $row['card_manageable'] =
                            true;

                        return $row;
                    }
                );

        $listedUserIds =
            $rows
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->values();

        $additionalStaffQuery =
            DB::table('users as user')
                ->leftJoin(
                    'employee_attendance_profiles as profile',
                    'profile.user_id',
                    '=',
                    'user.id'
                )
                ->whereRaw(
                    "LOWER(TRIM(COALESCE(user.status, ''))) = ?",
                    ['active']
                );

        if (
            $listedUserIds->isNotEmpty()
        ) {
            $additionalStaffQuery
                ->whereNotIn(
                    'user.id',
                    $listedUserIds
                );
        }

        $additionalStaff =
            $additionalStaffQuery
                ->orderBy('user.name')
                ->get([
                    'user.id',
                    'user.name as account_name',
                    'user.email',
                    'user.role',
                    'user.status',
                    'profile.display_name',
                    'profile.employee_code as profile_employee_code',
                    'profile.designation',
                    'profile.department',
                    'profile.card_style',
                ]);

        $additionalUserIds =
            $additionalStaff
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->values();

        $additionalCards =
            $additionalUserIds
                ->isEmpty()
                ? collect()
                : DB::table(
                    'employee_cards'
                )
                    ->whereIn(
                        'user_id',
                        $additionalUserIds
                    )
                    ->orderByDesc(
                        'issued_at'
                    )
                    ->orderByDesc('id')
                    ->get()
                    ->groupBy(
                        'user_id'
                    );

        foreach (
            $additionalStaff
            as $employee
        ) {
            $employeeCards =
                $additionalCards->get(
                    $employee->id,
                    collect()
                );

            $activeCard =
                $employeeCards->first(
                    fn ($card): bool =>
                        strtolower(
                            trim(
                                (string) $card->status
                            )
                        ) === 'active'
                );

            $displayName =
                filled(
                    $employee->display_name
                    ?? null
                )
                    ? $employee->display_name
                    : $employee->account_name;

            $rows->push([
                'id' =>
                    (int) $employee->id,

                'name' =>
                    $displayName,

                'account_name' =>
                    $employee->account_name,

                'email' =>
                    $employee->email,

                'role' =>
                    $employee->role,

                'status' =>
                    $employee->status,

                'designation' =>
                    $employee->designation
                    ?: $employee->role,

                'department' =>
                    $employee->department
                    ?: 'Staff',

                'card_style' =>
                    $employee->card_style,

                'expected_employee_code' =>
                    $employee
                        ->profile_employee_code,

                'employee_code' =>
                    $activeCard
                        ?->employee_code
                    ?? $employee
                        ->profile_employee_code,

                'attendance_required' =>
                    true,

                'has_card_history' =>
                    $employeeCards
                        ->isNotEmpty(),

                'card_history_count' =>
                    $employeeCards->count(),

                'active_card' =>
                    $activeCard
                        ? [
                            'id' =>
                                (int) $activeCard->id,

                            'employee_code' =>
                                $activeCard
                                    ->employee_code,

                            'status' =>
                                $activeCard
                                    ->status,

                            'issued_at' =>
                                $activeCard
                                    ->issued_at,

                            'expires_at' =>
                                $activeCard
                                    ->expires_at,
                        ]
                        : null,

                'cards' =>
                    $employeeCards
                        ->map(
                            fn ($card): array => [
                                'id' =>
                                    (int) $card->id,

                                'employee_code' =>
                                    $card
                                        ->employee_code,

                                'status' =>
                                    $card->status,

                                'issued_at' =>
                                    $card
                                        ->issued_at,

                                'expires_at' =>
                                    $card
                                        ->expires_at,

                                'revoked_at' =>
                                    $card
                                        ->revoked_at,
                            ]
                        )
                        ->values(),

                /*
                 * Attendance-only staff must not
                 * automatically enter the existing
                 * employee-card management flow.
                 */
                'card_manageable' =>
                    false,
            ]);
        }

        $rows =
            $rows
                ->sortBy(
                    fn (array $row): string =>
                        strtolower(
                            (string) (
                                $row['name']
                                ?? ''
                            )
                        )
                )
                ->values();

        return response()->json([
            'data' => $rows,
        ]);
    }

    public function issueCard(
        Request $request,
        int $user
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $employee =
            $this->findAgent($user);

        abort_unless(
            strtolower(
                trim(
                    (string) $employee->status
                )
            ) === 'active',
            422,
            'The employee account must be active before an ID card can be issued.'
        );

        $photo =
            $this->employeePhotoPayload(
                (int) $employee->id
            );

        abort_unless(
            (bool) (
                $photo['has_approved']
                ?? false
            ),
            422,
            'Approve the employee photo before generating the ID card.'
        );

        $employeeCode =
            strtoupper(
                trim(
                    (string) $employee
                        ->employee_code
                )
            );

        abort_unless(
            preg_match(
                '/^RR-(?:AG|FN|MT)-\d{4}$/',
                $employeeCode
            ) === 1,
            422,
            'The employee ID code is invalid.'
        );

        $replacing =
            DB::table('employee_cards')
                ->where(
                    'user_id',
                    $employee->id
                )
                ->where(
                    'status',
                    'active'
                )
                ->exists();

        $credential =
            'RRT-CARD-1.'
            .Str::random(72);

        $now = now();

        $cardId =
            DB::transaction(
                function () use (
                    $request,
                    $employee,
                    $employeeCode,
                    $credential,
                    $now
                ): int {
                    DB::table(
                        'employee_cards'
                    )
                        ->where(
                            'user_id',
                            $employee->id
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->update([
                            'status' =>
                                'revoked',

                            'revoked_at' =>
                                $now,

                            'revoked_by' =>
                                $request
                                    ->user()?->id,

                            'updated_at' =>
                                $now,
                        ]);

                    DB::table(
                        'agent_login_unlocks'
                    )
                        ->where(
                            'user_id',
                            $employee->id
                        )
                        ->whereNull(
                            'consumed_at'
                        )
                        ->update([
                            'consumed_at' =>
                                $now,

                            'updated_at' =>
                                $now,
                        ]);

                    return (int) DB::table(
                        'employee_cards'
                    )->insertGetId([
                        'user_id' =>
                            $employee->id,

                        'employee_code' =>
                            $employeeCode,

                        'credential_hash' =>
                            hash(
                                'sha256',
                                $credential
                            ),

                        'credential_encrypted' =>
                            Crypt::encryptString(
                                $credential
                            ),

                        'status' =>
                            'active',

                        'issued_at' =>
                            $now,

                        'expires_at' =>
                            null,

                        'revoked_at' =>
                            null,

                        'revoked_by' =>
                            null,

                        'created_by' =>
                            $request
                                ->user()?->id,

                        'created_at' =>
                            $now,

                        'updated_at' =>
                            $now,
                    ]);
                }
            );

        $card =
            DB::table('employee_cards')
                ->where(
                    'id',
                    $cardId
                )
                ->first();

        return response()->json([
            'message' =>
                $replacing
                    ? $employee->name
                        .'\'s employee card was reissued successfully.'
                    : $employee->name
                        .'\'s employee card was issued successfully.',

            'agent' => [
                'id' =>
                    (int) $employee->id,

                'name' =>
                    $employee->name,

                'email' =>
                    $employee->email,

                'role' =>
                    $employee->role,

                'designation' =>
                    $employee->designation,

                'department' =>
                    $employee->department,

                'card_style' =>
                    $employee->card_style,
            ],

            'card' => [
                'id' =>
                    (int) $card->id,

                'employee_code' =>
                    $card->employee_code,

                'status' =>
                    $card->status,

                'issued_at' =>
                    $card->issued_at,

                'expires_at' =>
                    $card->expires_at,

                'designation' =>
                    $employee->designation,

                'department' =>
                    $employee->department,

                'card_style' =>
                    $employee->card_style,
            ],

            'qr_credential' =>
                $credential,

            'photo_url' =>
                $photo['approved_url']
                ?? null,
        ], 201);
    }

    public function revokeCard(
        Request $request,
        int $card
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $row =
            DB::table('employee_cards')
                ->where(
                    'id',
                    $card
                )
                ->first();

        abort_unless(
            $row,
            404,
            'Employee card was not found.'
        );

        $employee =
            $this->findAgent(
                (int) $row->user_id
            );

        if ($row->status !== 'active') {
            return response()->json([
                'message' =>
                    $employee->name
                    .'\'s employee card is already inactive.',

                'card' => [
                    'id' =>
                        (int) $row->id,

                    'employee_code' =>
                        $row->employee_code,

                    'status' =>
                        $row->status,
                ],
            ]);
        }

        $now = now();

        DB::transaction(
            function () use (
                $request,
                $row,
                $now
            ): void {
                DB::table(
                    'employee_cards'
                )
                    ->where(
                        'id',
                        $row->id
                    )
                    ->where(
                        'status',
                        'active'
                    )
                    ->update([
                        'status' =>
                            'revoked',

                        'revoked_at' =>
                            $now,

                        'revoked_by' =>
                            $request
                                ->user()?->id,

                        'updated_at' =>
                            $now,
                    ]);

                DB::table(
                    'agent_login_unlocks'
                )
                    ->where(
                        'user_id',
                        $row->user_id
                    )
                    ->whereNull(
                        'consumed_at'
                    )
                    ->update([
                        'consumed_at' =>
                            $now,

                        'updated_at' =>
                            $now,
                    ]);
            }
        );

        return response()->json([
            'message' =>
                $employee->name
                .'\'s employee card was revoked.',

            'card' => [
                'id' =>
                    (int) $row->id,

                'employee_code' =>
                    $row->employee_code,

                'status' =>
                    'revoked',
            ],
        ]);
    }

    public function records(
        Request $request
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'user_id' => [
                'nullable',
                'integer',
            ],

            'from' => [
                'nullable',
                'date_format:Y-m-d',
            ],

            'to' => [
                'nullable',
                'date_format:Y-m-d',
            ],
        ]);

        $query = DB::table(
            'agent_attendance as attendance'
        )
            ->join(
                'users as user',
                'user.id',
                '=',
                'attendance.user_id'
            )
            ->leftJoin(
                'employee_cards as card',
                'card.id',
                '=',
                'attendance.employee_card_id'
            )
            ->select([
                'attendance.*',
                'user.name as agent_name',
                'user.email as agent_email',
                'card.employee_code',
            ]);

        if (
            ! empty(
                $data['user_id']
                ?? null
            )
        ) {
            $query->where(
                'attendance.user_id',
                (int) $data['user_id']
            );
        }

        if (
            filled(
                $data['from']
                ?? null
            )
        ) {
            $query->whereDate(
                'attendance.attendance_date',
                '>=',
                $data['from']
            );
        }

        if (
            filled(
                $data['to']
                ?? null
            )
        ) {
            $query->whereDate(
                'attendance.attendance_date',
                '<=',
                $data['to']
            );
        }

        $rows = $query
            ->orderByDesc(
                'attendance.attendance_date'
            )
            ->orderByDesc(
                'attendance.checked_in_at'
            )
            ->limit(500)
            ->get();

        // ALL_STAFF_LOGIN_EVENT_ATTENDANCE_FALLBACK_V1_20261007
        if (
            filled(
                $data['from']
                ?? null
            )
            || filled(
                $data['to']
                ?? null
            )
        ) {
            $fromDate =
                (string) (
                    $data['from']
                    ?? $data['to']
                );

            $toDate =
                (string) (
                    $data['to']
                    ?? $data['from']
                );

            $policy =
                app(
                    \App\Services\AttendanceLedgerService::class
                )->policy();

            $attendanceTimezone =
                (string) (
                    $policy['timezone']
                    ?? 'Asia/Karachi'
                );

            $storageTimezone =
                (string) config(
                    'app.timezone',
                    'UTC'
                );

            $windowStart =
                \Carbon\Carbon::createFromFormat(
                    'Y-m-d H:i:s',
                    $fromDate
                    .' 00:00:00',
                    $attendanceTimezone
                )
                    ->setTimezone(
                        $storageTimezone
                    );

            $windowEnd =
                \Carbon\Carbon::createFromFormat(
                    'Y-m-d H:i:s',
                    $toDate
                    .' 23:59:59',
                    $attendanceTimezone
                )
                    ->setTimezone(
                        $storageTimezone
                    );

            $loginQuery =
                DB::table(
                    'login_events as event'
                )
                    ->join(
                        'users as user',
                        'user.id',
                        '=',
                        'event.user_id'
                    )
                    ->leftJoin(
                        'employee_attendance_profiles as profile',
                        'profile.user_id',
                        '=',
                        'user.id'
                    )
                    ->where(
                        'event.status',
                        'success'
                    )
                    ->whereRaw(
                        "LOWER(TRIM(COALESCE(user.status, ''))) = ?",
                        ['active']
                    )
                    ->whereBetween(
                        'event.created_at',
                        [
                            $windowStart
                                ->format(
                                    'Y-m-d H:i:s'
                                ),
                            $windowEnd
                                ->format(
                                    'Y-m-d H:i:s'
                                ),
                        ]
                    )
                    ->orderBy(
                        'event.created_at'
                    );

            if (
                ! empty(
                    $data['user_id']
                    ?? null
                )
            ) {
                $loginQuery->where(
                    'event.user_id',
                    (int) $data[
                        'user_id'
                    ]
                );
            }

            $loginEvents =
                $loginQuery->get([
                    'event.id',
                    'event.user_id',
                    'event.created_at',
                    'event.ip_address',
                    'event.user_agent',
                    'user.name as account_name',
                    'user.email',
                    'user.role',
                    'profile.display_name',
                    'profile.employee_code as profile_employee_code',
                ]);

            $loginUserIds =
                $loginEvents
                    ->pluck('user_id')
                    ->unique()
                    ->map(
                        fn ($id): int =>
                            (int) $id
                    )
                    ->values();

            $activeCards =
                $loginUserIds
                    ->isEmpty()
                    ? collect()
                    : DB::table(
                        'employee_cards'
                    )
                        ->whereIn(
                            'user_id',
                            $loginUserIds
                        )
                        ->whereRaw(
                            "LOWER(TRIM(status)) = ?",
                            ['active']
                        )
                        ->orderByDesc(
                            'issued_at'
                        )
                        ->orderByDesc('id')
                        ->get()
                        ->groupBy(
                            'user_id'
                        );

            $existing =
                [];

            foreach (
                $rows
                as $row
            ) {
                $existing[
                    (int) $row->user_id
                    .'|'
                    .(string) $row
                        ->attendance_date
                ] = true;
            }

            foreach (
                $loginEvents
                as $event
            ) {
                $eventTime =
                    \Carbon\Carbon::parse(
                        (string) $event
                            ->created_at,
                        $storageTimezone
                    )
                        ->setTimezone(
                            $attendanceTimezone
                        );

                $attendanceDate =
                    $eventTime
                        ->toDateString();

                if (
                    $attendanceDate
                        < $fromDate
                    || $attendanceDate
                        > $toDate
                ) {
                    continue;
                }

                $key =
                    (int) $event->user_id
                    .'|'
                    .$attendanceDate;

                /*
                 * First successful login of the day
                 * is arrival. Existing real attendance
                 * always has priority.
                 */
                if (
                    isset(
                        $existing[$key]
                    )
                ) {
                    continue;
                }

                $activeCard =
                    $activeCards
                        ->get(
                            $event->user_id,
                            collect()
                        )
                        ->first();

                $rows->push(
                    (object) [
                        'id' =>
                            'login-event-'
                            .$event->id,

                        'user_id' =>
                            (int) $event
                                ->user_id,

                        'employee_card_id' =>
                            $activeCard
                                ?->id,

                        'attendance_date' =>
                            $attendanceDate,

                        'checked_in_at' =>
                            $eventTime
                                ->toIso8601String(),

                        'scheduled_start_at' =>
                            null,

                        'scheduled_end_at' =>
                            null,

                        'checked_out_at' =>
                            null,

                        'last_activity_at' =>
                            null,

                        'status' =>
                            'present',

                        'late_minutes' =>
                            0,

                        'early_leave_minutes' =>
                            0,

                        'worked_minutes' =>
                            null,

                        'check_out_method' =>
                            null,

                        'verification_method' =>
                            'Normal Login',

                        'verification_ip' =>
                            $event->ip_address,

                        'user_agent' =>
                            $event->user_agent,

                        'created_at' =>
                            $eventTime
                                ->toIso8601String(),

                        'updated_at' =>
                            $eventTime
                                ->toIso8601String(),

                        'agent_name' =>
                            filled(
                                $event
                                    ->display_name
                                ?? null
                            )
                                ? $event
                                    ->display_name
                                : $event
                                    ->account_name,

                        'agent_email' =>
                            $event->email,

                        'employee_code' =>
                            $activeCard
                                ?->employee_code
                            ?? $event
                                ->profile_employee_code,
                    ]
                );

                $existing[$key] =
                    true;
            }

            $rows =
                $rows
                    ->sortByDesc(
                        fn ($row): string =>
                            (string) $row
                                ->attendance_date
                            .' '
                            .(string) $row
                                ->checked_in_at
                    )
                    ->take(500)
                    ->values();
        }

        return response()->json([
            'data' => $rows,
        ]);
    }

    private function findAgent(
        int $user
    ): object {
        $employee =
            DB::table('users')
                ->where(
                    'id',
                    $user
                )
                ->first([
                    'id',
                    'name',
                    'email',
                    'role',
                    'status',
                ]);

        abort_unless(
            $employee,
            404,
            'Employee account was not found.'
        );

        $employee->account_name =
            $employee->name;

        $role =
            strtolower(
                trim(
                    (string) $employee->role
                )
            );

        if (
            in_array(
                $role,
                [
                    'agent',
                    'team lead',
                ],
                true
            )
        ) {
            $employee->display_name =
                $employee->name;

            $employee->employee_code =
                sprintf(
                    'RR-AG-%04d',
                    (int) $employee->id
                );

            $employee->designation =
                $role === 'team lead'
                    ? 'Team Lead'
                    : 'Agent';

            $employee->department =
                'Sales';

            $employee->card_style =
                'agent';

            $employee->attendance_required =
                true;

            return $employee;
        }

        $profile =
            DB::table(
                'employee_attendance_profiles'
            )
                ->where(
                    'user_id',
                    $employee->id
                )
                ->where(
                    'attendance_required',
                    true
                )
                ->first();

        abort_unless(
            $profile,
            422,
            'This user is not configured for employee card attendance.'
        );

        $employee->name =
            $profile->display_name;

        $employee->display_name =
            $profile->display_name;

        $employee->employee_code =
            $profile->employee_code;

        $employee->designation =
            $profile->designation;

        $employee->department =
            $profile->department;

        $employee->card_style =
            $profile->card_style;

        $employee->attendance_required =
            (bool) $profile
                ->attendance_required;

        return $employee;
    }

    // SENIOR_MANAGEMENT_CARD_PHASE2_V1

    private function employeePhotoPayload(
        int $user
    ): array {
        $photo = DB::table(
            'employee_id_photos'
        )
            ->where(
                'user_id',
                $user
            )
            ->first();

        if (! $photo) {
            return [
                'status' =>
                    'missing',

                'has_approved' =>
                    false,

                'has_pending' =>
                    false,

                'approved_url' =>
                    null,

                'pending_url' =>
                    null,

                'rejection_reason' =>
                    null,
            ];
        }

        return [
            'status' =>
                $photo->status,

            'has_approved' =>
                filled(
                    $photo->approved_path
                ),

            'has_pending' =>
                filled(
                    $photo->pending_path
                ),

            'approved_at' =>
                $photo->approved_at,

            'submitted_at' =>
                $photo->submitted_at,

            'rejection_reason' =>
                $photo->rejection_reason,

            'approved_url' =>
                filled(
                    $photo->approved_path
                )
                    ? '/api/attendance/photos/'
                        .$user
                        .'/image?variant=approved&v='
                        .rawurlencode(
                            (string) (
                                $photo->approved_at
                                ?? ''
                            )
                        )
                    : null,

            'pending_url' =>
                filled(
                    $photo->pending_path
                )
                    ? '/api/attendance/photos/'
                        .$user
                        .'/image?variant=pending&v='
                        .rawurlencode(
                            (string) (
                                $photo->submitted_at
                                ?? ''
                            )
                        )
                    : null,
        ];
    }

    private function storeEmployeePhoto(
        int $user,
        string $dataUrl
    ): string {
        if (
            strlen($dataUrl)
            > 4000000
        ) {
            abort(
                422,
                'Employee photo is too large.'
            );
        }

        if (
            ! preg_match(
                '/^data:image\/(jpeg|png|webp);base64,/i',
                $dataUrl,
                $match
            )
        ) {
            abort(
                422,
                'Only JPG, PNG or WebP employee photos are allowed.'
            );
        }

        $comma =
            strpos(
                $dataUrl,
                ','
            );

        abort_if(
            $comma === false,
            422,
            'Invalid employee photo.'
        );

        $binary =
            base64_decode(
                substr(
                    $dataUrl,
                    $comma + 1
                ),
                true
            );

        abort_if(
            $binary === false,
            422,
            'Invalid employee photo.'
        );

        abort_if(
            strlen($binary)
            > 2000000,
            422,
            'Employee photo must be smaller than 2 MB after processing.'
        );

        $image =
            @getimagesizefromstring(
                $binary
            );

        abort_unless(
            $image
            && in_array(
                $image['mime'] ?? '',
                [
                    'image/jpeg',
                    'image/png',
                    'image/webp',
                ],
                true
            ),
            422,
            'The uploaded file is not a valid employee photo.'
        );

        $extension = [
            'image/jpeg' =>
                'jpg',

            'image/png' =>
                'png',

            'image/webp' =>
                'webp',
        ][$image['mime']];

        $path =
            'employee-id-photos/'
            .$user
            .'/'
            .Str::uuid()
            .'.'
            .$extension;

        Storage::disk('local')
            ->put(
                $path,
                $binary
            );

        return $path;
    }

    private function authorizeAdmin(
        Request $request
    ): void {
        abort_unless(
            in_array(
                (string) $request->user()?->role,
                [
                    'Super Admin',
                    'Admin',
                ],
                true
            ),
            403,
            'Admin access is required for employee card and attendance management.'
        );
    }

    private function verificationFailed(): JsonResponse
    {
        return response()->json([
            'verified' => false,
            'code' => 'verification_failed',
            'message' =>
                'Your ID verification could not be completed. Please use your assigned employee card or contact management.',
        ], 422);
    }
}
