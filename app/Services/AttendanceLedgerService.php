<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class AttendanceLedgerService
{
    public function policy(): array
    {
        $row =
            DB::table(
                'attendance_policies'
            )
                ->where('id', 1)
                ->first();

        return [
            'timezone' =>
                $row->timezone
                ?? 'Asia/Karachi',

            'shift_start' =>
                $row->shift_start
                ?? '14:00',

            'shift_end' =>
                $row->shift_end
                ?? '22:00',

            'grace_minutes' =>
                (int) (
                    $row->grace_minutes
                    ?? 5
                ),

            'working_days' =>
                $this->workingDays(
                    $row->working_days
                    ?? null
                ),
        ];
    }

    public function recordCheckIn(
        int $attendanceId,
        CarbonInterface $now
    ): object {
        $record =
            DB::table(
                'agent_attendance'
            )
                ->where(
                    'id',
                    $attendanceId
                )
                ->first();

        if (! $record) {
            throw new \RuntimeException(
                'Attendance record was not found.'
            );
        }

        $policy =
            $this->policy();

        [
            $shiftStart,
            $shiftEnd,
        ] = $this->shift(
            (string) $record->attendance_date,
            $policy
        );

        $checkIn =
            Carbon::parse(
                $record->checked_in_at
            )
                ->setTimezone(
                    $policy['timezone']
                );

        $lateMinutes =
            max(
                0,
                intdiv(
                    max(
                        0,
                        $checkIn->timestamp
                        - $shiftStart->timestamp
                    ),
                    60
                )
            );

        DB::table(
            'agent_attendance'
        )
            ->where(
                'id',
                $attendanceId
            )
            ->update([
                'scheduled_start_at' =>
                    $this->storageTime(
                        $shiftStart
                    ),

                'scheduled_end_at' =>
                    $this->storageTime(
                        $shiftEnd
                    ),

                'checked_out_at' =>
                    null,

                'last_activity_at' =>
                    $now,

                'late_minutes' =>
                    $lateMinutes,

                'early_leave_minutes' =>
                    0,

                'worked_minutes' =>
                    null,

                'check_out_method' =>
                    null,

                'updated_at' =>
                    $now,
            ]);

        return DB::table(
            'agent_attendance'
        )
            ->where(
                'id',
                $attendanceId
            )
            ->first();
    }

    // FINANCE_NORMAL_LOGIN_ATTENDANCE_V7_2
    public function recordNormalLoginCheckIn(
        int $userId,
        CarbonInterface $now,
        ?string $ip = null,
        ?string $userAgent = null
    ): object {
        $policy =
            $this->policy();

        $attendanceDate =
            Carbon::parse(
                $now
            )
                ->setTimezone(
                    $policy['timezone']
                )
                ->toDateString();

        return DB::transaction(
            function () use (
                $userId,
                $now,
                $ip,
                $userAgent,
                $attendanceDate
            ): object {
                $card =
                    DB::table(
                        'employee_cards'
                    )
                        ->where(
                            'user_id',
                            $userId
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->where(
                            function ($query) use ($now): void {
                                $query
                                    ->whereNull(
                                        'expires_at'
                                    )
                                    ->orWhere(
                                        'expires_at',
                                        '>',
                                        $now
                                    );
                            }
                        )
                        ->orderByDesc(
                            'id'
                        )
                        ->first();

                if (! $card) {
                    throw new \RuntimeException(
                        'No active employee card linkage was found.'
                    );
                }

                $record =
                    DB::table(
                        'agent_attendance'
                    )
                        ->where(
                            'user_id',
                            $userId
                        )
                        ->where(
                            'attendance_date',
                            $attendanceDate
                        )
                        ->lockForUpdate()
                        ->first();

                if (! $record) {
                    $attendanceId =
                        DB::table(
                            'agent_attendance'
                        )
                            ->insertGetId([
                                'user_id' =>
                                    $userId,

                                'employee_card_id' =>
                                    (int) $card->id,

                                'attendance_date' =>
                                    $attendanceDate,

                                'checked_in_at' =>
                                    $now,

                                'scheduled_start_at' =>
                                    null,

                                'scheduled_end_at' =>
                                    null,

                                'checked_out_at' =>
                                    null,

                                'last_activity_at' =>
                                    $now,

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
                                    $ip,

                                'user_agent' =>
                                    substr(
                                        (string) (
                                            $userAgent
                                            ?? ''
                                        ),
                                        0,
                                        2000
                                    ),

                                'created_at' =>
                                    $now,

                                'updated_at' =>
                                    $now,
                            ]);
                } else {
                    $attendanceId =
                        (int) $record->id;

                    $updates = [
                        'checked_out_at' =>
                            null,

                        'last_activity_at' =>
                            $now,

                        'early_leave_minutes' =>
                            0,

                        'worked_minutes' =>
                            null,

                        'check_out_method' =>
                            null,

                        'updated_at' =>
                            $now,
                    ];

                    if (
                        ! $record->checked_in_at
                    ) {
                        $updates[
                            'checked_in_at'
                        ] =
                            $now;
                    }

                    if (
                        ! filled(
                            $record
                                ->verification_method
                            ?? null
                        )
                    ) {
                        $updates[
                            'verification_method'
                        ] =
                            'Normal Login';
                    }

                    DB::table(
                        'agent_attendance'
                    )
                        ->where(
                            'id',
                            $attendanceId
                        )
                        ->update(
                            $updates
                        );
                }

                return $this
                    ->recordCheckIn(
                        $attendanceId,
                        $now
                    );
            }
        );
    }


    public function heartbeat(
        int $userId,
        CarbonInterface $now
    ): void {
        $record =
            $this->activeRecord(
                $userId,
                $now
            );

        if (! $record) {
            return;
        }

        DB::table(
            'agent_attendance'
        )
            ->where(
                'id',
                $record->id
            )
            ->update([
                'last_activity_at' =>
                    $now,

                'updated_at' =>
                    $now,
            ]);
    }

    public function checkOut(
        int $userId,
        CarbonInterface $now,
        string $method = 'logout'
    ): void {
        // ATTENDANCE_EXPLICIT_LOGOUT_ONLY_V6
        $method =
            strtolower(
                trim($method)
            );

        if ($method !== 'logout') {
            return;
        }

        $record =
            $this->activeRecord(
                $userId,
                $now
            );

        if (
            ! $record
            || ! $record->checked_in_at
        ) {
            return;
        }

        $policy =
            $this->policy();

        $checkIn =
            Carbon::parse(
                $record->checked_in_at
            );

        if (
            $now->timestamp
            < $checkIn->timestamp
        ) {
            return;
        }

        $scheduledEnd =
            $record->scheduled_end_at
                ? Carbon::parse(
                    $record->scheduled_end_at
                )
                : $this->storageTime(
                    $this->shift(
                        (string) $record->attendance_date,
                        $policy
                    )[1]
                );

        $workedMinutes =
            intdiv(
                max(
                    0,
                    $now->timestamp
                    - $checkIn->timestamp
                ),
                60
            );

        $earlyLeaveMinutes =
            intdiv(
                max(
                    0,
                    $scheduledEnd->timestamp
                    - $now->timestamp
                ),
                60
            );

        DB::table(
            'agent_attendance'
        )
            ->where(
                'id',
                $record->id
            )
            ->update([
                'checked_out_at' =>
                    $now,

                'last_activity_at' =>
                    $now,

                'worked_minutes' =>
                    $workedMinutes,

                'early_leave_minutes' =>
                    $earlyLeaveMinutes,

                'check_out_method' =>
                    'logout',

                'updated_at' =>
                    $now,
            ]);
    }

    /*
     * ATTENDANCE_MONTHLY_REPORT_V1
     */
    public function monthly(
        int $userId,
        string $month
    ): array {
        if (
            ! preg_match(
                '/^\d{4}-\d{2}$/',
                $month
            )
        ) {
            throw new \InvalidArgumentException(
                'Invalid attendance month.'
            );
        }

        $policy =
            $this->policy();

        $timezone =
            $policy['timezone'];

        try {
            $start =
                Carbon::createFromFormat(
                    'Y-m-d H:i:s',
                    $month
                    .'-01 00:00:00',
                    $timezone
                )
                    ->startOfMonth();

            $end =
                $start
                    ->copy()
                    ->endOfMonth();
        } catch (\Throwable) {
            throw new \InvalidArgumentException(
                'Invalid attendance month.'
            );
        }

        $employee =
            DB::table('users')
                ->where(
                    'id',
                    $userId
                )
                ->first([
                    'id',
                    'name',
                    'email',
                    'role',
                    'status',
                ]);

        if (! $employee) {
            throw new \RuntimeException(
                'Employee was not found.'
            );
        }

        $profile =
            DB::table(
                'employee_attendance_profiles'
            )
                ->where(
                    'user_id',
                    $userId
                )
                ->first();

        $attendance =
            DB::table(
                'agent_attendance'
            )
                ->where(
                    'user_id',
                    $userId
                )
                ->whereBetween(
                    'attendance_date',
                    [
                        $start->toDateString(),
                        $end->toDateString(),
                    ]
                )
                ->orderBy(
                    'attendance_date'
                )
                ->get()
                ->keyBy(
                    'attendance_date'
                );

        // ALL_STAFF_MONTHLY_LOGIN_FALLBACK_V1_20261007
        if (
            \Illuminate\Support\Facades\Schema::hasTable(
                'login_events'
            )
        ) {
            $storageTimezone =
                (string) config(
                    'app.timezone',
                    'UTC'
                );

            $eventWindowStart =
                $start
                    ->copy()
                    ->startOfDay()
                    ->setTimezone(
                        $storageTimezone
                    );

            $eventWindowEnd =
                $end
                    ->copy()
                    ->endOfDay()
                    ->setTimezone(
                        $storageTimezone
                    );

            $loginEvents =
                DB::table(
                    'login_events'
                )
                    ->where(
                        'user_id',
                        $userId
                    )
                    ->where(
                        'status',
                        'success'
                    )
                    ->whereBetween(
                        'created_at',
                        [
                            $eventWindowStart
                                ->format(
                                    'Y-m-d H:i:s'
                                ),
                            $eventWindowEnd
                                ->format(
                                    'Y-m-d H:i:s'
                                ),
                        ]
                    )
                    ->orderBy(
                        'created_at'
                    )
                    ->get([
                        'id',
                        'created_at',
                        'ip_address',
                        'user_agent',
                    ]);

            foreach (
                $loginEvents
                as $event
            ) {
                $eventTime =
                    Carbon::parse(
                        (string) $event
                            ->created_at,
                        $storageTimezone
                    )
                        ->setTimezone(
                            $timezone
                        );

                $eventDate =
                    $eventTime
                        ->toDateString();

                if (
                    $eventDate
                        < $start
                            ->toDateString()
                    || $eventDate
                        > $end
                            ->toDateString()
                    || $attendance
                        ->has(
                            $eventDate
                        )
                ) {
                    continue;
                }

                /*
                 * Do not invent logout / worked hours.
                 * This is successful-login evidence only.
                 */
                $attendance->put(
                    $eventDate,
                    (object) [
                        'id' =>
                            'login-event-'
                            .$event->id,

                        'user_id' =>
                            $userId,

                        'employee_card_id' =>
                            null,

                        'attendance_date' =>
                            $eventDate,

                        'checked_in_at' =>
                            $eventTime
                                ->copy()
                                ->setTimezone(
                                    $storageTimezone
                                )
                                ->format(
                                    'Y-m-d H:i:s'
                                ),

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
                                ->copy()
                                ->setTimezone(
                                    $storageTimezone
                                )
                                ->format(
                                    'Y-m-d H:i:s'
                                ),

                        'updated_at' =>
                            $eventTime
                                ->copy()
                                ->setTimezone(
                                    $storageTimezone
                                )
                                ->format(
                                    'Y-m-d H:i:s'
                                ),
                    ]
                );
            }
        }

        $leaves =
            DB::table(
                'attendance_leave_days'
            )
                ->where(
                    'user_id',
                    $userId
                )
                ->whereBetween(
                    'attendance_date',
                    [
                        $start->toDateString(),
                        $end->toDateString(),
                    ]
                )
                ->get()
                ->keyBy(
                    'attendance_date'
                );

        $today =
            Carbon::now(
                $timezone
            )
                ->startOfDay();

        $now =
            Carbon::now(
                $timezone
            );

        $rows = [];

        $summary = [
            'month' =>
                $month,

            'working_days' =>
                0,

            'completed_working_days' =>
                0,

            'present_days' =>
                0,

            'on_time_days' =>
                0,

            'late_arrivals' =>
                0,

            'absent_days' =>
                0,

            'approved_leaves' =>
                0,

            'half_days' =>
                0,

            'early_departures' =>
                0,

            'total_late_minutes' =>
                0,

            'total_early_leave_minutes' =>
                0,

            'total_worked_minutes' =>
                0,

            'average_arrival_time' =>
                null,

            'attendance_percentage' =>
                0,
        ];

        $arrivalSeconds = [];

        for (
            $day = $start->copy();
            $day->lte($end);
            $day->addDay()
        ) {
            if (
                ! in_array(
                    $day->dayOfWeekIso,
                    $policy[
                        'working_days'
                    ],
                    true
                )
            ) {
                continue;
            }

            $summary[
                'working_days'
            ]++;

            $date =
                $day->toDateString();

            $record =
                $attendance->get(
                    $date
                );

            $leave =
                $leaves->get(
                    $date
                );

            [
                $shiftStart,
                $shiftEnd,
            ] = $this->shift(
                $date,
                $policy
            );

            $status =
                'Scheduled';

            $checkIn = null;
            $checkOut = null;
            $checkOutSource = null;

            $lateMinutes = 0;
            $earlyLeaveMinutes = 0;
            $workedMinutes = 0;

            $verificationMethod = null;

            $dateIsPast =
                $day->lt(
                    $today
                );

            $dateIsToday =
                $day->isSameDay(
                    $today
                );

            if (
                $dateIsPast
                || $dateIsToday
            ) {
                $summary[
                    'completed_working_days'
                ]++;
            }

            if ($record) {
                if (
                    $record->checked_in_at
                ) {
                    $checkIn =
                        Carbon::parse(
                            $record->checked_in_at
                        )
                            ->setTimezone(
                                $timezone
                            );
                }

                $storedCheckOutMethod =
                    strtolower(
                        trim(
                            (string) (
                                $record
                                    ->check_out_method
                                ?? ''
                            )
                        )
                    );

                $hasExplicitLogout =
                    (bool) $record
                        ->checked_out_at
                    && in_array(
                        $storedCheckOutMethod,
                        [
                            '',
                            'logout',
                        ],
                        true
                    );

                if ($hasExplicitLogout) {
                    $checkOut =
                        Carbon::parse(
                            $record
                                ->checked_out_at
                        )
                            ->setTimezone(
                                $timezone
                            );

                    $checkOutSource =
                        'logout';
                } elseif ($checkIn) {
                    $checkOutSource =
                        'no_logout';
                }

                if ($checkIn) {
                    $lateMinutes =
                        max(
                            0,
                            intdiv(
                                max(
                                    0,
                                    $checkIn
                                        ->timestamp
                                    - $shiftStart
                                        ->timestamp
                                ),
                                60
                            )
                        );

                    $arrivalSeconds[] =
                        (
                            $checkIn->hour
                            * 3600
                        )
                        + (
                            $checkIn->minute
                            * 60
                        )
                        + $checkIn->second;
                }

                if (
                    $checkIn
                    && $checkOut
                    && $checkOut->gte(
                        $checkIn
                    )
                ) {
                    $workedMinutes =
                        intdiv(
                            $checkOut
                                ->timestamp
                            - $checkIn
                                ->timestamp,
                            60
                        );

                    $earlyLeaveMinutes =
                        max(
                            0,
                            intdiv(
                                max(
                                    0,
                                    $shiftEnd
                                        ->timestamp
                                    - $checkOut
                                        ->timestamp
                                ),
                                60
                            )
                        );
                }

                $isLate =
                    $lateMinutes
                    > $policy[
                        'grace_minutes'
                    ];

                if (
                    $leave
                    && $leave->leave_type
                        === 'half_day'
                ) {
                    $status =
                        'Half Day';

                    $summary[
                        'half_days'
                    ]++;
                } else {
                    $status =
                        $isLate
                            ? 'Late'
                            : 'Present';
                }

                $summary[
                    'present_days'
                ]++;

                if ($isLate) {
                    $summary[
                        'late_arrivals'
                    ]++;

                    $summary[
                        'total_late_minutes'
                    ] +=
                        $lateMinutes;
                } else {
                    $summary[
                        'on_time_days'
                    ]++;
                }

                if (
                    $earlyLeaveMinutes > 0
                ) {
                    $summary[
                        'early_departures'
                    ]++;

                    $summary[
                        'total_early_leave_minutes'
                    ] +=
                        $earlyLeaveMinutes;
                }

                $summary[
                    'total_worked_minutes'
                ] +=
                    $workedMinutes;

                $verificationMethod =
                    $record
                        ->verification_method;
            } elseif (
                $leave
                && $leave->leave_type
                    === 'approved_leave'
            ) {
                $status =
                    'Approved Leave';

                $summary[
                    'approved_leaves'
                ]++;
            } elseif (
                $leave
                && $leave->leave_type
                    === 'half_day'
            ) {
                $status =
                    'Half Day';

                $summary[
                    'half_days'
                ]++;
            } elseif ($dateIsPast) {
                $status =
                    'Absent';

                $summary[
                    'absent_days'
                ]++;
            } elseif (
                $dateIsToday
                && $now->gt(
                    $shiftStart
                        ->copy()
                        ->addMinutes(
                            $policy[
                                'grace_minutes'
                            ]
                        )
                )
            ) {
                $status =
                    'Absent';

                $summary[
                    'absent_days'
                ]++;
            }

            $rows[] = [
                'date' =>
                    $date,

                'day' =>
                    $day->format(
                        'l'
                    ),

                'status' =>
                    $status,

                'scheduled_start' =>
                    $shiftStart
                        ->format(
                            'H:i'
                        ),

                'scheduled_end' =>
                    $shiftEnd
                        ->format(
                            'H:i'
                        ),

                'checked_in_at' =>
                    $checkIn
                        ? $checkIn
                            ->toISOString()
                        : null,

                'check_in_time' =>
                    $checkIn
                        ? $checkIn
                            ->format(
                                'H:i:s'
                            )
                        : null,

                'late_minutes' =>
                    $lateMinutes,

                'checked_out_at' =>
                    $checkOut
                        ? $checkOut
                            ->toISOString()
                        : null,

                'check_out_time' =>
                    $checkOut
                        ? $checkOut
                            ->format(
                                'H:i:s'
                            )
                        : null,

                'check_out_source' =>
                    $checkOutSource,

                'early_leave_minutes' =>
                    $earlyLeaveMinutes,

                'worked_minutes' =>
                    $workedMinutes,

                'worked_display' =>
                    $checkOut
                        ? $this->duration(
                            $workedMinutes
                        )
                        : (
                            $checkIn
                                ? 'Incomplete'
                                : '—'
                        ),

                'verification_method' =>
                    $verificationMethod,

                'leave_type' =>
                    $leave->leave_type
                    ?? null,

                'leave_note' =>
                    $leave->note
                    ?? null,
            ];
        }

        if ($arrivalSeconds) {
            $averageSeconds =
                (int) round(
                    array_sum(
                        $arrivalSeconds
                    )
                    / count(
                        $arrivalSeconds
                    )
                );

            $summary[
                'average_arrival_time'
            ] =
                sprintf(
                    '%02d:%02d',
                    intdiv(
                        $averageSeconds,
                        3600
                    ),
                    intdiv(
                        $averageSeconds % 3600,
                        60
                    )
                );
        }

        $attendanceBase =
            max(
                0,
                $summary[
                    'completed_working_days'
                ]
                - $summary[
                    'approved_leaves'
                ]
            );

        if ($attendanceBase > 0) {
            $summary[
                'attendance_percentage'
            ] =
                round(
                    min(
                        100,
                        (
                            $summary[
                                'present_days'
                            ]
                            / $attendanceBase
                        )
                        * 100
                    ),
                    1
                );
        }

        $summary[
            'total_worked_display'
        ] =
            $this->duration(
                $summary[
                    'total_worked_minutes'
                ]
            );

        $summary[
            'total_late_display'
        ] =
            $this->duration(
                $summary[
                    'total_late_minutes'
                ]
            );

        $summary[
            'total_early_leave_display'
        ] =
            $this->duration(
                $summary[
                    'total_early_leave_minutes'
                ]
            );

        return [
            'employee' => [
                'id' =>
                    (int) $employee->id,

                'name' =>
                    $profile->display_name
                    ?? $employee->name,

                'email' =>
                    $employee->email,

                'role' =>
                    $employee->role,

                'employee_code' =>
                    $profile->employee_code
                    ?? sprintf(
                        'RR-AG-%04d',
                        (int) $employee->id
                    ),
            ],

            'policy' =>
                $policy,

            'summary' =>
                $summary,

            'rows' =>
                $rows,
        ];
    }

    private function duration(
        int $minutes
    ): string {
        $minutes =
            max(
                0,
                $minutes
            );

        return sprintf(
            '%dh %02dm',
            intdiv(
                $minutes,
                60
            ),
            $minutes % 60
        );
    }

    private function activeRecord(
        int $userId,
        CarbonInterface $now
    ): ?object {
        if ($userId < 1) {
            return null;
        }

        $policy =
            $this->policy();

        $attendanceDate =
            Carbon::parse($now)
                ->setTimezone(
                    $policy['timezone']
                )
                ->toDateString();

        $record =
            DB::table(
                'agent_attendance'
            )
                ->where(
                    'user_id',
                    $userId
                )
                ->where(
                    'attendance_date',
                    $attendanceDate
                )
                ->whereNull(
                    'checked_out_at'
                )
                ->first();

        if ($record) {
            return $record;
        }

        return DB::table(
            'agent_attendance'
        )
            ->where(
                'user_id',
                $userId
            )
            ->whereNull(
                'checked_out_at'
            )
            ->where(
                'checked_in_at',
                '>=',
                Carbon::parse($now)
                    ->subHours(18)
            )
            ->orderByDesc(
                'checked_in_at'
            )
            ->first();
    }

    private function shift(
        string $date,
        array $policy
    ): array {
        $start =
            Carbon::createFromFormat(
                'Y-m-d H:i',
                $date
                .' '
                .$policy['shift_start'],
                $policy['timezone']
            );

        $end =
            Carbon::createFromFormat(
                'Y-m-d H:i',
                $date
                .' '
                .$policy['shift_end'],
                $policy['timezone']
            );

        if ($end->lte($start)) {
            $end->addDay();
        }

        return [
            $start,
            $end,
        ];
    }

    private function storageTime(
        CarbonInterface $time
    ): Carbon {
        return Carbon::parse($time)
            ->setTimezone(
                config(
                    'app.timezone',
                    'UTC'
                )
            );
    }

    private function workingDays(
        mixed $value
    ): array {
        if (is_string($value)) {
            $value =
                json_decode(
                    $value,
                    true
                );
        }

        if (! is_array($value)) {
            return [
                1,
                2,
                3,
                4,
                5,
                6,
            ];
        }

        return array_values(
            array_map(
                'intval',
                $value
            )
        );
    }
}
