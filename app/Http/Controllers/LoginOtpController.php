<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class LoginOtpController extends Controller
{
    private const PENDING = 'rr_login_otp_pending';
    private const VERIFIED = 'rr_login_otp_verified';

    public function start(Request $request): JsonResponse
    {
        // TASK74_OTP_OFF_SWITCH_V1
        // OFF by default. Existing OTP implementation is preserved.
        if (! is_file(storage_path('app/rr-login-otp-enabled.flag'))) {
            return response()->json([
                'otp_required' => false,
            ]);
        }


        $data = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'string'],
            'attendance_unlock_token' => [
                'nullable', 'string', 'max:255'
            ],
            'scope' => [
                'nullable', 'string',
                'in:crm,agent,finance,marketing'
            ],
        ]);

        $email = strtolower(trim($data['email']));
        $scope = strtolower((string) ($data['scope'] ?? ''));

        $request->session()->forget([
            self::PENDING, self::VERIFIED
        ]);

        $user = User::query()
            ->where('email', $email)
            ->first();

        // TASK_74AH: Validate credentials before sending OTP.
        // Passwordless login requires the same unconsumed
        // Windows Hello proof as the final login endpoint.
        if (
            ! $user
            || ($user->status ?? 'Active') !== 'Active'
        ) {
            throw ValidationException::withMessages([
                'email' => 'Invalid login details.',
            ]);
        }

        $password = (string) ($data['password'] ?? '');
        $unlockToken = trim(
            (string) ($data['attendance_unlock_token'] ?? '')
        );

        $validPassword =
            $password !== ''
            && Hash::check(
                $password,
                (string) $user->password
            );

        $validWindowsHello = false;

        if (
            $password === ''
            && $unlockToken !== ''
            && in_array($scope, ['agent', 'marketing'], true)
        ) {
            $browser = substr(
                (string) $request->userAgent(),
                0,
                2000
            );

            $validWindowsHello = DB::table(
                'agent_login_unlocks'
            )
                ->where('user_id', $user->id)
                ->where(
                    'token_hash',
                    hash('sha256', $unlockToken)
                )
                ->where(
                    'verification_method',
                    'card_image_windows_hello'
                )
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->where('verification_ip', $request->ip())
                ->where('user_agent', $browser)
                ->exists();
        }

        if (! $validPassword && ! $validWindowsHello) {
            throw ValidationException::withMessages([
                'email' => 'Invalid login details.',
            ]);
        }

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

        if ($otpExempt) {
            return response()->json([
                'otp_required' => false,
                'message' => 'Proceed with password login.',
            ]);
        }

        // TASK_74Z: Do not send OTP to reserved email domains.
        if (
            ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || preg_match(
                '/\.(?:local|invalid|test|example)$/i',
                $email
            ) === 1
        ) {
            throw ValidationException::withMessages([
                'email' => 'This account needs a deliverable email address for login verification. Contact an administrator.',
            ]);
        }

        $code = sprintf('%06d', random_int(0, 999999));

        if (
            in_array(
                config('mail.default'),
                ['log', 'array'],
                true
            )
            || !config('mail.from.address')
        ) {
            abort(503, 'OTP email delivery unavailable.');
        }

        try {
            Mail::send(
                'emails.auth.login-code',
                ['code' => $code],
                function ($message) use ($email) {
                    $message
                        ->to($email)
                        ->from(
                            config('mail.from.address'),
                            'RR Travels CRM'
                        )
                        ->subject(
                            'RR Travels CRM - Login Verification'
                        );
                }
            );
        } catch (\Throwable $e) {
            report($e);
            abort(503, 'Could not send verification email.');
        }

        $request->session()->put(self::PENDING, [
            'user_id' => (int) $user->id,
            'email' => $email,
            'scope' => $scope,
            'hash' => $this->digest($code),
            'expires' => time() + 300,
            'resend_after' => time() + 60,
            'attempts' => 0,
            'resends' => 0,
        ]);

        return response()->json([
            'otp_required' => true,
            'message' => 'Verification code sent.',
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'regex:/^\d{6}$/D']
        ]);

        $pending = $request->session()->get(self::PENDING);

        abort_unless(
            is_array($pending),
            419,
            'Start login again.'
        );

        if (time() > (int) ($pending['expires'] ?? 0)) {
            $request->session()->forget(self::PENDING);
            abort(419, 'Verification code expired.');
        }

        if ((int) $pending['attempts'] >= 5) {
            $request->session()->forget(self::PENDING);
            abort(429, 'Too many attempts.');
        }

        if (!hash_equals(
            (string) $pending['hash'],
            $this->digest($data['code'])
        )) {
            $pending['attempts']++;
            $request->session()->put(
                self::PENDING, $pending
            );
            abort(422, 'Incorrect verification code.');
        }

        $request->session()->forget(self::PENDING);

        $request->session()->put(self::VERIFIED, [
            'user_id' => (int) ($pending['user_id'] ?? 0),
            'email' => $pending['email'],
            'scope' => $pending['scope'],
            'expires' => time() + 90,
        ]);

        return response()->json([
            'otp_verified' => true
        ]);
    }

    public function resend(Request $request): JsonResponse
    {
        $pending = $request->session()->get(self::PENDING);

        abort_unless(
            is_array($pending),
            419,
            'Start login again.'
        );

        abort_if(
            time() > (int) $pending['expires'],
            419,
            'Verification expired.'
        );

        abort_if(
            time() < (int) $pending['resend_after'],
            429,
            'Wait before resending.'
        );

        abort_if(
            (int) $pending['resends'] >= 2,
            429,
            'Resend limit reached.'
        );

        $code = sprintf('%06d', random_int(0, 999999));

        try {
            Mail::send(
                'emails.auth.login-code',
                ['code' => $code],
                function ($message) use ($pending) {
                    $message
                        ->to($pending['email'])
                        ->from(
                            config('mail.from.address'),
                            'RR Travels CRM'
                        )
                        ->subject(
                            'RR Travels CRM - Login Verification'
                        );
                }
            );
        } catch (\Throwable $e) {
            report($e);
            abort(503, 'Could not resend verification email.');
        }

        $pending['hash'] = $this->digest($code);
        $pending['expires'] = time() + 300;
        $pending['resend_after'] = time() + 60;
        $pending['attempts'] = 0;
        $pending['resends']++;

        $request->session()->put(
            self::PENDING, $pending
        );

        return response()->json([
            'otp_required' => true,
            'message' => 'New code sent.'
        ]);
    }

    private function digest(string $code): string
    {
        return hash_hmac(
            'sha256',
            $code,
            (string) config('app.key')
        );
    }
}
