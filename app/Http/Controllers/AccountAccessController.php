<?php

namespace App\Http\Controllers;

use App\Models\SubscriptionAccessCode;
use App\Models\SubscriptionAccessCodeRedemption;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountAccessController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function unlock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:120'],
        ]);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (($user->subscription ?? 'pending') === 'active' && ($user->status ?? 'Active') === 'Active') {
            return response()->json(['user' => $user->fresh()]);
        }

        $hash = SubscriptionAccessCode::hashCode($data['code']);

        $updatedUser = DB::transaction(function () use ($hash, $request, $user) {
            $accessCode = SubscriptionAccessCode::query()
                ->where('code_hash', $hash)
                ->lockForUpdate()
                ->first();

            if (! $accessCode || ! $accessCode->isRedeemable()) {
                throw ValidationException::withMessages([
                    'code' => 'Access code is invalid, expired, or already used.',
                ]);
            }

            $accessCode->increment('used_count');

            SubscriptionAccessCodeRedemption::query()->create([
                'subscription_access_code_id' => $accessCode->id,
                'user_id' => $user->id,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'used_at' => now(),
            ]);

            $user->forceFill([
                'subscription' => 'active',
                'status' => 'Active',
            ])->save();

            return $user->fresh();
        });

        $this->audit->log($request, 'account.access_code_unlocked', User::class, $updatedUser->id, null, [
            'email' => $updatedUser->email,
        ]);

        return response()->json(['user' => $updatedUser]);
    }
}
