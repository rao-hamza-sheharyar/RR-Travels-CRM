<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PresenceController extends Controller
{
    // REALTIME_AGENT_PRESENCE_V1
    public function heartbeat(
        Request $request
    ): JsonResponse {
        $user = $request->user();

        abort_unless($user, 401);

        $now = now();

        $user->forceFill([
            'last_seen_at' => $now,
        ])->save();

        // ATTENDANCE_HEARTBEAT_V5
        app(
            \App\Services\AttendanceLedgerService::class
        )->heartbeat(
            (int) $user->id,
            $now
        );

        return response()->json([
            'user_id' => $user->id,
            'presence_status' => 'online',
            'server_time' => $now->toIso8601String(),
        ])->header(
            'Cache-Control',
            'no-store, no-cache, must-revalidate'
        );
    }

    public function agents(
        Request $request
    ): JsonResponse {
        abort_unless(
            $request->user()?->role === 'Super Admin',
            403,
            'Super Admin access required.'
        );

        $agents = DB::table('users')
            ->where('role', 'Agent')
            ->when(
                Schema::hasColumn('users', 'is_active'),
                fn (Builder $query) =>
                    $query->where('is_active', true)
            )
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('status')
                    ->orWhereRaw(
                        "LOWER(status) NOT IN "
                        ."('inactive','disabled','deleted')"
                    );
            })
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'email',
                'role',
                'status',
                'last_seen_at',
            ])
            ->map(function (object $agent): array {
                $presence =
                    $this->presenceStatus(
                        $agent->last_seen_at
                    );

                return [
                    'id' => (int) $agent->id,
                    'agent_id' => (int) $agent->id,
                    'name' => $agent->name,
                    'email' => $agent->email,
                    'role' => $agent->role,

                    'account_status' =>
                        $agent->status,

                    'presence_status' =>
                        $presence,

                    'last_seen_at' =>
                        $agent->last_seen_at
                            ? Carbon::parse(
                                $agent->last_seen_at
                            )->toIso8601String()
                            : null,

                    'last_seen_human' =>
                        $agent->last_seen_at
                            ? Carbon::parse(
                                $agent->last_seen_at
                            )->diffForHumans()
                            : 'Never seen',
                ];
            })
            ->sortBy(function (array $agent): string {
                $rank = match (
                    $agent['presence_status']
                ) {
                    'online' => '1',
                    'away' => '2',
                    default => '3',
                };

                return $rank.'-'.strtolower(
                    $agent['name']
                );
            })
            ->values();

        return response()->json([
            'agents' => $agents,

            'counts' => [
                'online' =>
                    $agents
                        ->where(
                            'presence_status',
                            'online'
                        )
                        ->count(),

                'away' =>
                    $agents
                        ->where(
                            'presence_status',
                            'away'
                        )
                        ->count(),

                'offline' =>
                    $agents
                        ->where(
                            'presence_status',
                            'offline'
                        )
                        ->count(),
            ],

            'server_time' =>
                now()->toIso8601String(),
        ])->header(
            'Cache-Control',
            'no-store, no-cache, must-revalidate'
        );
    }

    // ACCURATE_PRESENCE_TIMESTAMP_V2
    private function presenceStatus(
        mixed $lastSeenAt
    ): string {
        if (! $lastSeenAt) {
            return 'offline';
        }

        $lastSeenTimestamp =
            Carbon::parse($lastSeenAt)
                ->timestamp;

        $seconds = max(
            0,
            now()->timestamp
                - $lastSeenTimestamp
        );

        // Browser heartbeat runs every 10 seconds.
        if ($seconds <= 30) {
            return 'online';
        }

        // Away is only a temporary fallback when
        // the live socket connection is unavailable.
        if ($seconds <= 75) {
            return 'away';
        }

        return 'offline';
    }
}
