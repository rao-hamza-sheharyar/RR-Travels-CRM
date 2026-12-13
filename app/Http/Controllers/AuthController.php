<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user(),
        ]);
    }

    // EMPLOYEE_CARD_LOGIN_VALIDATION_BYPASS_V2
    // LOGIN_AND_INVOICE_REPAIR_V1
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['nullable', 'string'],
            'scope' => [
                'nullable',
                'string',
                Rule::in([
                    'crm',
                    'agent',
                    'finance',
                    'marketing',
                ]),
            ],
            'attendance_unlock_token' => [
                'nullable',
                'string',
                'max:255',
            ],
        ]);

        $email =
            strtolower($data['email']);

        $credentials = [
            'email' =>
                $email,

            'password' =>
                $data['password']
                ?? '',
        ];

        $scope =
            strtolower(
                (string) (
                    $data['scope']
                    ?? ''
                )
            );

        $user =
            User::query()
                ->where(
                    'email',
                    $email
                )
                ->first();

        // TASK74_OTP_OFF_SWITCH_V1
        if (is_file(storage_path('app/rr-login-otp-enabled.flag'))) {
        // TASK_74J: Password login requires email OTP.
        // Preserve existing biometric login conditions.
        // TASK_74AB: Exact account exemptions, never role-wide.
        $otpExempt = $user !== null && (
            (
                (int) $user->id === 1
                && (string) $user->role === 'Super Admin'
                && str_ends_with(
                    strtolower(trim((string) $user->email)),
                    '.local'
                )
            )
            || (
                (int) $user->id === 12
                && (string) $user->role === 'Finance Team'
            )
        );

        // TASK_74AD: OTP required for all authentication methods,
        // including verified Windows Hello / card login.
        // Exact exemptions remain limited to User IDs 1 and 12.
        if (! $otpExempt) {
            $otp = $request->session()->pull(
                'rr_login_otp_verified'
            );

            abort_unless(
                is_array($otp)
                && $user !== null
                && (int) ($otp['user_id'] ?? 0) === (int) $user->id
                && (int) ($otp['expires'] ?? 0) >= time()
                && hash_equals(
                    (string) ($otp['email'] ?? ''),
                    $email
                )
                && hash_equals(
                    (string) ($otp['scope'] ?? ''),
                    $scope
                ),
                428,
                'Verify your email code before login.'
            );
        }

        }
        $suspicion =
            $this->loginSuspicion(
                $request,
                $user,
                $email
            );

        /*
         * CARD_IMAGE_WINDOWS_HELLO_AUTH_V2
         *
         * Passwordless completion is accepted only
         * after a user-bound Windows Hello ceremony.
         */
        if (
            $credentials['password']
            === ''
        ) {
            $unlockToken =
                trim(
                    (string) (
                        $data[
                            'attendance_unlock_token'
                        ]
                        ?? ''
                    )
                );

            $browser =
                substr(
                    (string) $request->userAgent(),
                    0,
                    2000
                );

            $biometricLogin =
                $user
                && in_array(
                    $scope,
                    [
                        'agent',
                        'marketing',
                    ],
                    true
                )
                && $unlockToken !== ''
                && DB::table(
                    'agent_login_unlocks'
                )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->where(
                        'token_hash',
                        hash(
                            'sha256',
                            $unlockToken
                        )
                    )
                    ->where(
                        'verification_method',
                        'card_image_windows_hello'
                    )
                    ->whereNull(
                        'consumed_at'
                    )
                    ->where(
                        'expires_at',
                        '>',
                        now()
                    )
                    ->where(
                        'verification_ip',
                        $request->ip()
                    )
                    ->where(
                        'user_agent',
                        $browser
                    )
                    ->exists();

            if (! $biometricLogin) {
                $this->recordLoginEvent(
                    $request,
                    $user,
                    $email,
                    'failed',
                    true,
                    $suspicion
                        ?: 'CRM password or Windows Hello verification is required'
                );

                throw ValidationException::withMessages([
                    'email' =>
                        'Complete card and Windows Hello verification, or enter your CRM password.',
                ]);
            }

            Auth::guard('web')->login(
                $user,
                false
            );
        } elseif (
            ! Auth::attempt(
                $credentials,
                false
            )
        ) {
            $this->recordLoginEvent(
                $request,
                $user,
                $email,
                'failed',
                true,
                $suspicion
                    ?: 'Invalid password or email'
            );

            throw ValidationException::withMessages([
                'email' =>
                    'The username or password you entered is incorrect',
            ]);
        }

        $request
            ->session()
            ->regenerate();

        $user =
            $request->user();

        if (
            ($user->status ?? 'Active')
            !== 'Active'
        ) {
            $this->recordLoginEvent(
                $request,
                $user,
                $email,
                'blocked',
                true,
                'Inactive user attempted login'
            );

            $this->audit->log(
                $request,
                'auth.login.blocked',
                User::class,
                $user->id,
                null,
                [
                    'email' =>
                        $email,

                    'reason' =>
                        'Inactive user attempted login',
                ]
            );

            Auth::guard('web')->logout();

            $request
                ->session()
                ->invalidate();

            $request
                ->session()
                ->regenerateToken();

            throw ValidationException::withMessages([
                'email' =>
                    'This account is not active. Please contact an administrator.',
            ]);
        }

        if (
            $scope !== ''
            && ! $this->scopeMatchesRole(
                $user,
                $scope
            )
        ) {
            $reason =
                'Selected login scope does not match account role';

            $this->recordLoginEvent(
                $request,
                $user,
                $email,
                'blocked',
                true,
                $reason
            );

            $this->audit->log(
                $request,
                'auth.login.scope_blocked',
                User::class,
                $user->id,
                null,
                [
                    'email' =>
                        $email,

                    'scope' =>
                        $scope,

                    'role' =>
                        $user->role,

                    'reason' =>
                        $reason,
                ]
            );

            Auth::guard('web')->logout();

            $request
                ->session()
                ->invalidate();

            $request
                ->session()
                ->regenerateToken();

            throw ValidationException::withMessages([
                'email' =>
                    $this->scopeMismatchMessage(
                        $scope
                    ),
            ]);
        }

        $attendance = null;

        $attendanceRequired =
            strtolower(
                trim(
                    (string) $user->role
                )
            ) === 'agent'
            || DB::table(
                'employee_attendance_profiles'
            )
                ->where(
                    'user_id',
                    $user->id
                )
                ->where(
                    'attendance_required',
                    true
                )
                ->exists();

        // AGENT_NORMAL_LOGIN_TEMP_20260827
        $temporaryAgentNormalLoginToday =
            strtolower(
                trim(
                    (string) $user->role
                )
            ) === 'agent'
            && now()
                ->setTimezone(
                    'Asia/Karachi'
                )
                ->toDateString()
                === '2026-08-27';

        if (
            $temporaryAgentNormalLoginToday
        ) {
            /*
             * 27 Aug 2026 only:
             * card verification is temporarily
             * bypassed for Agent password login.
             */
            $attendanceRequired =
                false;
        }

        // SENIOR_MANAGEMENT_ATTENDANCE_AUTH_V1
        // MARKETING_CARD_SCAN_HIDDEN_UNTIL_RESTORE_V1_1
        $normalizedLoginRole =
            strtolower(
                trim(
                    (string) $user->role
                )
            );

        $marketingCardScanHidden =
            in_array(
                $normalizedLoginRole,
                [
                    'marketing',
                    'marketing team',
                    'marketing technology',
                    'marketing & technology',
                    'marketing and technology',
                    'marketing & tech',
                ],
                true
            );

        if (
            $marketingCardScanHidden
        ) {
            $attendanceRequired =
                false;
        }

        // EMPLOYEE_CARD_SCAN_HIDDEN_UNTIL_MANUAL_RESTORE_V1
        $temporaryEmployeeCardBypassRole =
            strtolower(
                trim(
                    (string) $user->role
                )
            );

        $temporaryEmployeeCardBypass =
            in_array(
                $temporaryEmployeeCardBypassRole,
                [
                    // TEAM_LEAD_NORMAL_LOGIN_ATTENDANCE_V1_20261007
                    'agent',
                    'team lead',
                    'marketing',
                    'marketing team',
                    'marketing technology',
                    'marketing & technology',
                    'marketing and technology',
                    'marketing & tech',
                ],
                true
            );

        if (
            $temporaryEmployeeCardBypass
        ) {
            $attendanceRequired =
                false;
        }

        /*
         * EMPLOYEE_CARD_GATE_MANUAL_OFF_SCOPE_V3
         *
         * Employee card verification is manually
         * disabled for Agent and Marketing login
         * scopes until management restores it.
         *
         * Scope is used intentionally instead of
         * account role because Marketing workspace
         * users can hold Manager-type roles.
         */
        $employeeCardGateManuallyDisabled =
            in_array(
                $scope,
                [
                    'agent',
                    'marketing',
                ],
                true
            );

        if (
            $employeeCardGateManuallyDisabled
        ) {
            $attendanceRequired =
                false;
        }

        if ($attendanceRequired) {
            $attendance =
                $this->completeAgentAttendanceLogin(
                    $request,
                    $user,
                    $email,
                    $data[
                        'attendance_unlock_token'
                    ] ?? null
                );
        }

        /*
         * AGENT_NORMAL_LOGIN_TEMP_20260827
         *
         * Card scan is disabled for Agents only
         * on 27 Aug 2026. Record successful
         * password login as today's arrival where
         * an active employee card exists.
         *
         * Attendance recording failure must not
         * block the temporary Agent login.
         */
        if (
            $temporaryAgentNormalLoginToday
        ) {
            try {
                $attendance =
                    app(
                        \App\Services\AttendanceLedgerService::class
                    )->recordNormalLoginCheckIn(
                        (int) $user->id,
                        now(),
                        $request->ip(),
                        (string) $request->userAgent()
                    );
            } catch (\Throwable $exception) {
                report(
                    $exception
                );
            }
        }

                // EMPLOYEE_CARD_SCAN_NORMAL_LOGIN_ATTENDANCE_V1
        if (
            isset(
                $temporaryEmployeeCardBypass
            )
            && $temporaryEmployeeCardBypass
        ) {
            try {
                app(
                    \App\Services\AttendanceLedgerService::class
                )->recordNormalLoginCheckIn(
                    (int) $user->id,
                    now(),
                    $request->ip(),
                    (string) $request->userAgent()
                );
            } catch (\Throwable $exception) {
                report(
                    $exception
                );
            }
        }

// FINANCE_NORMAL_LOGIN_ATTENDANCE_V7_2
        $isAfzaalFinance =
            ! $attendanceRequired
            && (int) $user->id === 12
            && strtolower(
                trim(
                    (string) $user->email
                )
            ) === 'finance@rrtravels.co.uk'
            && strtolower(
                trim(
                    (string) $user->role
                )
            ) === 'finance team';

        if ($isAfzaalFinance) {
            try {
                $attendance =
                    app(
                        \App\Services\AttendanceLedgerService::class
                    )->recordNormalLoginCheckIn(
                        (int) $user->id,
                        now(),
                        $request->ip(),
                        (string) $request->userAgent()
                    );
            } catch (\Throwable $exception) {
                /*
                 * Attendance must never lock the
                 * Finance Team out of the CRM.
                 */
                report(
                    $exception
                );
            }
        }

        $this->recordLoginEvent(
            $request,
            $user,
            $email,
            'success',
            $suspicion !== null,
            $suspicion
        );

        $this->updateLastLogin(
            $request,
            $user
        );

        $this->audit->log(
            $request,
            $suspicion
                ? 'auth.login.suspicious'
                : 'auth.login.success',
            User::class,
            $user->id,
            null,
            [
                'email' =>
                    $email,

                'suspicious' =>
                    $suspicion !== null,

                'reason' =>
                    $suspicion,
            ]
        );

        return response()->json([
            'user' =>
                $user,

            'redirect_to' =>
                $this->redirectAfterLogin(
                    $user,
                    $scope
                ),

            'attendance' =>
                $attendance,

            'csrf_token' =>
                $request
                    ->session()
                    ->token(),

            'security' => [
                'suspicious' =>
                    $suspicion !== null,

                'reason' =>
                    $suspicion,
            ],
        ]);
    }

    private function completeAgentAttendanceLogin(
        Request $request,
        User $user,
        string $email,
        ?string $unlockToken
    ): array {
        $hasCardHistory =
            DB::table('employee_cards')
                ->where(
                    'user_id',
                    $user->id
                )
                ->exists();

        if (! $hasCardHistory) {
            return [
                'required' => false,
                'verified' => false,
                'already_recorded' => false,
                'message' =>
                    'Employee card has not been issued yet.',
            ];
        }

        if (! filled($unlockToken)) {
            $this->rejectAgentAttendanceLogin(
                $request,
                $user,
                $email,
                'Employee ID verification is required before login.'
            );
        }

        $now = now();

        $browser =
            substr(
                (string) $request->userAgent(),
                0,
                2000
            );

        $unlock =
            DB::table(
                'agent_login_unlocks as unlock'
            )
                ->join(
                    'employee_cards as card',
                    'card.id',
                    '=',
                    'unlock.employee_card_id'
                )
                ->where(
                    'unlock.user_id',
                    $user->id
                )
                ->where(
                    'unlock.token_hash',
                    hash(
                        'sha256',
                        trim(
                            (string) $unlockToken
                        )
                    )
                )
                ->whereNull(
                    'unlock.consumed_at'
                )
                ->where(
                    'unlock.expires_at',
                    '>',
                    $now
                )
                ->where(
                    'card.user_id',
                    $user->id
                )
                ->where(
                    'card.status',
                    'active'
                )
                ->where(
                    function ($query) use ($now): void {
                        $query
                            ->whereNull(
                                'card.expires_at'
                            )
                            ->orWhere(
                                'card.expires_at',
                                '>',
                                $now
                            );
                    }
                )
                ->select([
                    'unlock.id',
                    'unlock.employee_card_id',
                    'unlock.verification_ip',
                    'unlock.user_agent',
                      'unlock.verification_method',
                      'card.employee_code',
                ])
                ->first();

        if (! $unlock) {
            $this->rejectAgentAttendanceLogin(
                $request,
                $user,
                $email,
                'Your ID verification has expired or is no longer valid. Please scan your employee card again.'
            );
        }

        if (
            (string) $unlock->verification_ip
                !== (string) $request->ip()
            || (string) $unlock->user_agent
                !== $browser
        ) {
            $this->rejectAgentAttendanceLogin(
                $request,
                $user,
                $email,
                'Your ID verification could not be matched to this device. Please scan your employee card again.'
            );
        }

        $attendanceDate =
            $now->toDateString();

        try {
            [
                $alreadyRecorded,
                $attendance,
            ] = DB::transaction(
                function () use (
                    $request,
                    $user,
                    $unlock,
                    $now,
                    $attendanceDate
                ): array {
                    $consumed =
                        DB::table(
                            'agent_login_unlocks'
                        )
                            ->where(
                                'id',
                                $unlock->id
                            )
                            ->whereNull(
                                'consumed_at'
                            )
                            ->where(
                                'expires_at',
                                '>',
                                $now
                            )
                            ->update([
                                'consumed_at' =>
                                    $now,

                                'updated_at' =>
                                    $now,
                            ]);

                    if ($consumed !== 1) {
                        throw new \RuntimeException(
                            'Attendance unlock token could not be consumed.'
                        );
                    }

                    $alreadyRecorded =
                        DB::table(
                            'agent_attendance'
                        )
                            ->where(
                                'user_id',
                                $user->id
                            )
                            ->where(
                                'attendance_date',
                                $attendanceDate
                            )
                            ->exists();

                    if (! $alreadyRecorded) {
                        DB::table(
                            'agent_attendance'
                        )->insertOrIgnore([
                            'user_id' =>
                                $user->id,

                            'employee_card_id' =>
                                $unlock->employee_card_id,

                            'attendance_date' =>
                                $attendanceDate,

                            'checked_in_at' =>
                                $now,

                            'status' =>
                                'present',

                            'verification_method' =>
                                $unlock
                                      ->verification_method
                                  ?: 'card_qr_password',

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

                    $attendance =
                        DB::table(
                            'agent_attendance'
                        )
                            ->where(
                                'user_id',
                                $user->id
                            )
                            ->where(
                                'attendance_date',
                                $attendanceDate
                            )
                            ->first();

                    if (! $attendance) {
                        throw new \RuntimeException(
                            'Attendance record could not be completed.'
                        );
                    }

                    return [
                        $alreadyRecorded,
                        $attendance,
                    ];
                }
            );
        } catch (\RuntimeException) {
            $this->rejectAgentAttendanceLogin(
                $request,
                $user,
                $email,
                'Your ID verification could not be completed. Please scan your employee card again.'
            );
        }

        /*
         * ATTENDANCE_DAILY_LEDGER_V5
         */
        app(
            \App\Services\AttendanceLedgerService::class
        )->recordCheckIn(
            (int) $attendance->id,
            $now
        );

        return [
            'required' =>
                true,

            'verified' =>
                true,

            'already_recorded' =>
                $alreadyRecorded,

            'employee_code' =>
                $unlock->employee_code,

            'attendance_id' =>
                (int) $attendance->id,

            'attendance_date' =>
                $attendance->attendance_date,

            'checked_in_at' =>
                $attendance->checked_in_at,

            'status' =>
                $attendance->status,

            'message' =>
                $alreadyRecorded
                    ? 'Your attendance has already been recorded. CRM access is now unlocked.'
                    : 'Your ID verification and attendance have been completed successfully. CRM access is now unlocked.',
        ];
    }

    private function rejectAgentAttendanceLogin(
        Request $request,
        User $user,
        string $email,
        string $reason
    ): void {
        $this->recordLoginEvent(
            $request,
            $user,
            $email,
            'blocked',
            true,
            $reason
        );

        $this->audit->log(
            $request,
            'auth.login.attendance_blocked',
            User::class,
            $user->id,
            null,
            [
                'email' =>
                    $email,

                'reason' =>
                    $reason,
            ]
        );

        Auth::guard('web')->logout();

        $request
            ->session()
            ->invalidate();

        $request
            ->session()
            ->regenerateToken();

        abort(
            422,
            $reason
        );
    }

    // MARKETING_USER18_SCOPED_ACCESS_V1
    private function isDedicatedMarketingAccount(
        User $user
    ): bool {
        $email = strtolower(trim((string) $user->email));

        return $email === 'shehroz@rrtravels.co.uk'
            || (
                (int) $user->id === 18
                && $email === 'devilalone930@gmail.com'
            );
    }

    private function redirectAfterLogin(User $user, string $scope = ''): string
    {
        $normalizedRole = strtolower(str_replace(['-', ' '], '_', trim((string) $user->role)));
        $email = strtolower(trim((string) $user->email));

        if ($this->isDedicatedMarketingAccount($user)) {
            return '/marketing/dashboard';
        }

        if ($scope === 'finance' || in_array($normalizedRole, ['finance', 'finance_team'], true)) {
            return '/finance/dashboard';
        }

        return '/';
    }

    private function scopeMatchesRole(User $user, string $scope): bool
    {
        $role = strtolower(str_replace(['-', ' '], '_', trim((string) $user->role)));
        $email = strtolower(trim((string) $user->email));

        return match ($scope) {
            'agent' => in_array(
                $role,
                ['agent', 'team_lead'],
                true
            ),

            'finance' => in_array(
                $role,
                ['finance', 'finance_team'],
                true
            ),

            'marketing' =>
                $role === 'manager'
                && $this->isDedicatedMarketingAccount($user),

            'crm' =>
                in_array(
                    $role,
                    ['super_admin', 'admin', 'manager', 'visa_officer'],
                    true
                )
                && ! $this->isDedicatedMarketingAccount($user),

            default => false,
        };
    }

    private function scopeMismatchMessage(string $scope): string
    {
        return match ($scope) {
            'agent' =>
                'This account is not assigned to the Agent panel.',

            'finance' =>
                'This account is not assigned to the Finance Team panel.',

            'marketing' =>
                'This account is not assigned to the Marketing & Technology panel.',

            default =>
                'This account is not assigned to the CRM Admin panel.',
        };
    }

    // MARKETING_TECHNOLOGY_AUTH_V2

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'access_code' => ['nullable', 'string', 'max:120'],
        ]);

        $accessCode = (string) config('app.crm_access_code');

        $user = User::create([
            'name' => $data['name'],
            'email' => strtolower($data['email']),
            'password' => Hash::make($data['password']),
            'role' => 'Agent',
            'subscription' => $accessCode !== '' && hash_equals($accessCode, (string) ($data['access_code'] ?? ''))
                ? 'active'
                : 'pending',
        ]);
        $this->audit->log($request, 'auth.registered', User::class, $user->id, null, [
            'email' => $user->email,
            'subscription' => $user->subscription,
            'access_code_used' => filled($data['access_code'] ?? null),
        ]);

        return response()->json([
            'user' => $user,
        ], 201);
    }

    public function logout(Request $request): JsonResponse
    {
        // AUTH_LOGOUT_HARDENING_V1
        $user = $request->user();

        $sessionId =
            $request
                ->session()
                ->getId();

        /*
         * Attendance is important, but an
         * attendance-side exception must never
         * prevent the authenticated session from
         * being terminated.
         */
        if ($user) {
            try {
                app(
                    \App\Services\AttendanceLedgerService::class
                )->checkOut(
                    (int) $user->id,
                    now(),
                    'logout'
                );
            } catch (\Throwable $exception) {
                report(
                    $exception
                );
            }
        }

        /*
         * Presence is also secondary to the
         * security-critical logout operation.
         */
        if ($user) {
            try {
                $hasOtherActiveSession =
                    false;

                if (
                    config(
                        'session.driver'
                    ) === 'database'
                    && Schema::hasTable(
                        (string) config(
                            'session.table',
                            'sessions'
                        )
                    )
                ) {
                    $hasOtherActiveSession =
                        DB::table(
                            (string) config(
                                'session.table',
                                'sessions'
                            )
                        )
                            ->where(
                                'user_id',
                                $user->id
                            )
                            ->where(
                                'id',
                                '!=',
                                $sessionId
                            )
                            ->where(
                                'last_activity',
                                '>=',
                                now()
                                    ->subMinutes(2)
                                    ->timestamp
                            )
                            ->exists();
                }

                if (
                    ! $hasOtherActiveSession
                ) {
                    $user->forceFill([
                        'last_seen_at' =>
                            now()
                                ->subMinutes(
                                    10
                                ),
                    ])->save();
                }
            } catch (\Throwable $exception) {
                report(
                    $exception
                );
            }
        }

        if ($user) {
            try {
                $this->audit->log(
                    $request,
                    'auth.logout',
                    User::class,
                    $user->id,
                    null,
                    [
                        'session_id' =>
                            $sessionId,
                    ]
                );
            } catch (\Throwable $exception) {
                report(
                    $exception
                );
            }
        }

        Auth::guard('web')
            ->logout();

        $request
            ->session()
            ->invalidate();

        $request
            ->session()
            ->regenerateToken();

        return response()->json([
            'logged_out' =>
                true,

            'csrf_token' =>
                $request
                    ->session()
                    ->token(),
        ]);
    }


    public function csrf(Request $request): JsonResponse
    {
        $request->session()->regenerateToken();

        return response()->json([
            'csrf_token' => $request->session()->token(),
        ]);
    }

    public function changePassword(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->filled('new_password') && ! $request->filled('password')) {
            $request->merge([
                'password' => $request->input('new_password'),
                'password_confirmation' => $request->input('confirm_password', $request->input('new_password_confirmation')),
            ]);
        }

        $data = $request->validate([
            'password' => ['required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);
        $user = $request->user();

        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'password' => 'Choose a new password that is different from your temporary password.',
            ]);
        }

        $user->forceFill([
            'password' => Hash::make($data['password']),
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        $request->session()->regenerate();
        $this->audit->log($request, 'auth.password.changed', User::class, $user->id);

        $freshUser = $user->fresh();

        if ($request->expectsJson() || $request->is('auth/*')) {
            return response()->json([
                'user' => $freshUser,
                'redirect_to' => $this->redirectAfterLogin($freshUser, $request->is('finance/*') ? 'finance' : ''),
            ]);
        }

        return redirect($this->redirectAfterLogin($freshUser, $request->is('finance/*') ? 'finance' : ''))
            ->with('status', 'Password changed successfully.');
    }

    public function sessions(Request $request): JsonResponse
    {
        abort_unless(config('session.driver') === 'database', 404, 'Session list is only available with database sessions.');

        $currentSessionId = $request->session()->getId();

        $sessions = DB::table((string) config('session.table', 'sessions'))
            ->leftJoin('users', 'users.id', '=', 'sessions.user_id')
            ->orderByDesc('sessions.last_activity')
            ->limit(200)
            ->get([
                'sessions.id',
                'sessions.user_id',
                'users.name',
                'users.email',
                'sessions.ip_address',
                'sessions.user_agent',
                'sessions.last_activity',
            ])
            ->map(fn ($session) => [
                'id' => $session->id,
                'user_id' => $session->user_id,
                'name' => $session->name,
                'email' => $session->email,
                'ip_address' => $session->ip_address,
                'user_agent' => $session->user_agent,
                'last_activity' => date('c', (int) $session->last_activity),
                'current' => hash_equals((string) $session->id, $currentSessionId),
            ]);

        return response()->json($sessions);
    }

    public function loginEvents(): JsonResponse
    {
        abort_unless(Schema::hasTable('login_events'), 404, 'Login audit trail is not available until migrations run.');

        return response()->json(
            DB::table('login_events')
                ->leftJoin('users', 'users.id', '=', 'login_events.user_id')
                ->orderByDesc('login_events.created_at')
                ->limit(200)
                ->get([
                    'login_events.id',
                    'login_events.email',
                    'users.name',
                    'login_events.status',
                    'login_events.ip_address',
                    'login_events.suspicious',
                    'login_events.reason',
                    'login_events.created_at',
                ])
        );
    }

    public function destroySession(Request $request, string $id): JsonResponse
    {
        abort_unless(config('session.driver') === 'database', 404, 'Session management is only available with database sessions.');
        abort_if(hash_equals($request->session()->getId(), $id), 422, 'Use logout to end your current session.');

        DB::table((string) config('session.table', 'sessions'))->where('id', $id)->delete();
        $this->audit->log($request, 'auth.session.revoked', 'session', null, null, ['session_id' => $id]);

        return response()->json(['revoked' => true]);
    }

    public function destroyOtherSessions(Request $request): JsonResponse
    {
        abort_unless(config('session.driver') === 'database', 404, 'Session management is only available with database sessions.');

        $deleted = DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $request->user()->id)
            ->where('id', '!=', $request->session()->getId())
            ->delete();

        $this->audit->log($request, 'auth.sessions.revoked_other', User::class, $request->user()->id, null, ['deleted' => $deleted]);

        return response()->json(['deleted' => $deleted]);
    }

    private function loginSuspicion(Request $request, ?User $user, string $email): ?string
    {
        $recentFailures = Schema::hasTable('login_events')
            ? DB::table('login_events')
                ->where('email', $email)
                ->where('status', 'failed')
                ->where('created_at', '>=', now()->subMinutes(30))
                ->count()
            : 0;

        if ($recentFailures >= 5) {
            return 'Multiple failed login attempts in the last 30 minutes';
        }

        if (! $user) {
            return null;
        }

        if (($user->status ?? 'Active') !== 'Active') {
            return 'Inactive user attempted login';
        }

        if (($user->last_login_ip ?? null) && $user->last_login_ip !== $request->ip()) {
            return 'Login from a new IP address';
        }

        $agent = substr((string) $request->userAgent(), 0, 255);

        if (($user->last_user_agent ?? null) && $user->last_user_agent !== $agent) {
            return 'Login from a new browser or device';
        }

        return null;
    }

    private function recordLoginEvent(Request $request, ?User $user, string $email, string $status, bool $suspicious, ?string $reason): void
    {
        if (! Schema::hasTable('login_events')) {
            return;
        }

        DB::table('login_events')->insert([
            'user_id' => $user?->id,
            'email' => $email,
            'status' => $status,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
            'suspicious' => $suspicious,
            'reason' => $reason,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function updateLastLogin(Request $request, User $user): void
    {
        $user->forceFill([
            // REALTIME_PRESENCE_LOGIN_V1
            'last_login_at' => now(),
            'last_seen_at' => now(),
            'last_login_ip' => $request->ip(),
            'last_user_agent' => substr((string) $request->userAgent(), 0, 255),
        ])->save();
    }
}
