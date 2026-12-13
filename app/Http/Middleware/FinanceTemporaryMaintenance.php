<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class FinanceTemporaryMaintenance
{
    // Automatically expires 48 hours after activation.
    private const EXPIRES_AT = 1794647427;

    private function isFinance($user): bool
    {
        if (! $user) {
            return false;
        }

        $role = strtolower(
            trim((string) ($user->role ?? ''))
        );

        $role = preg_replace('/[\s_-]+/', ' ', $role);

        return in_array(
            $role,
            ['finance', 'finance team'],
            true
        );
    }

    private function maintenanceResponse(Request $request)
    {
        $remaining = max(1, self::EXPIRES_AT - time());
        $ends = gmdate('Y-m-d H:i', self::EXPIRES_AT).' UTC';

        $headers = [
            'Cache-Control' => 'private, no-store',
            'Retry-After' => (string) $remaining,
        ];

        $message = 'Finance workspace is temporarily '
            .'unavailable for administrator-scheduled '
            .'maintenance. Please contact your '
            .'administrator for urgent access.';

        if ($request->is('api/*') || $request->expectsJson()) {
            return new JsonResponse([
                'message' => $message,
                'maintenance' => true,
                'maintenance_ends_at' => $ends,
            ], 503, $headers);
        }

        $html = '<!doctype html><html lang="en">'
            .'<head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex,nofollow">'
            .'<title>Finance Workspace Maintenance - RR Travels</title>'
            .'<style>'
            .'*,*::before,*::after{box-sizing:border-box}'
            .'body{margin:0;min-height:100vh;display:grid;place-items:center;'
            .'padding:24px;font-family:Arial,sans-serif;'
            .'background:#f4f6f8;color:#172b3d}'
            .'main{width:min(100%,540px);background:white;'
            .'border:1px solid #dbe2e9;border-radius:16px;'
            .'padding:36px;box-shadow:0 16px 45px #142b3c12}'
            .'small{color:#557184;font-weight:700;letter-spacing:.1em}'
            .'h1{font-size:30px;line-height:1.2;margin:20px 0 12px}'
            .'p{line-height:1.7;color:#536779}'
            .'.time{padding:14px;background:#f1f5f9;border-radius:8px}'
            .'body{background:#d9dde2;color:#28323e}'
            .'main{width:min(100%,760px);background:transparent;'
            .'border:0;box-shadow:none;text-align:center;padding:46px 25px}'
            .'.status-code{font-size:clamp(80px,15vw,132px);'
            .'font-weight:900;line-height:1;letter-spacing:-.07em;'
            .'color:#485563;margin:24px 0}'
            .'h1{font-size:clamp(32px,5vw,48px);'
            .'line-height:1.12;margin:10px 0 22px}'
            .'p{font-size:17px;color:#53616e}'
            .'.time{margin-top:24px;padding:18px;'
            .'background:#eceff2;border:1px solid #c5ccd3}'
            .'</style></head><body><main>'
            .'<small>RR TRAVELS CRM · FINANCE TEAM</small>'
            .'<div class="status-code">503</div>'
            .'<h1>Finance Workspace Temporarily Unavailable</h1>'
            .'<p>'.$message.'</p>'
            .'<p class="time">Maintenance scheduled until '
            .htmlspecialchars($ends, ENT_QUOTES, 'UTF-8')
            .'. Access will restore automatically.</p>'
            .'</main></body></html>';

        return new Response($html, 503, $headers);
    }

    public function handle(Request $request, Closure $next)
    {
        if (time() >= self::EXPIRES_AT) {
            return $next($request);
        }

        // FM2: Complete the normal login and session handshake.
        // Finance dashboard itself shows full-screen maintenance.
        if ($request->is(
            'auth/login', 'api/auth/login',
            'auth/me', 'api/auth/me',
            'auth/csrf', 'api/auth/csrf',
            'auth/logout', 'api/auth/logout'
        )) {
            return $next($request);
        }

        if ($this->isFinance($request->user())) {
            return $this->maintenanceResponse($request);
        }

        return $next($request);
    }
}
