<?php

namespace App\Http\Middleware;

use App\Support\CrmNightLockState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnforceCrmNightLock
{
    public function __construct(
        private CrmNightLockState $nightLock
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Keep provider callbacks, customer signing and
        // essential public/health routes independent of CRM lock.
        if ($request->is(
            'up',
            'webhooks',
            'webhooks/*',
            'sign',
            'sign/*',
            'privacy-policy',
            'terms',
            'data-deletion'
        )) {
            return $next($request);
        }

        // CRM_TASK76_STORAGE_EXEMPT_V1
        // Preserve Laravel's existing file serving and upload routes.
        if (
            $request->is('storage/*')
            && in_array(
                $request->method(),
                ['GET', 'HEAD', 'PUT'],
                true
            )
        ) {
            return $next($request);
        }

        if (!$this->nightLock->isLockedAt()) {
            return $next($request);
        }

        if (
            $request->is('api/*')
            || $request->is('auth/*')
            || $request->expectsJson()
        ) {
            return response()->json([
                'message' => 'RR Travels CRM is temporarily closed.',
                'code' => 'CRM_NIGHT_LOCK',
            ], 423)->header('Cache-Control', 'no-store');
        }

        $html = <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>RR Travels CRM — Closed</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;
background:radial-gradient(circle at 25% 15%,#123560,#07111f 65%);
color:#eff6ff;font-family:Arial,Helvetica,sans-serif;padding:24px}
main{width:100%;max-width:520px;text-align:center;padding:48px 30px;
border:1px solid #29496e;border-radius:22px;
background:rgba(9,25,46,.9);box-shadow:0 22px 80px #0007}
.symbol{font-size:44px;margin-bottom:18px}
h1{font-size:28px;line-height:1.3;margin:0 0 16px}
p{color:#b6c8e1;line-height:1.7;font-size:15px}
.small{font-size:12px;color:#88a5c7;margin-top:28px}
</style>
</head>
<body>
<main>
<div class="symbol">🔒</div>
<h1>RR Travels CRM is Closed</h1>
<p>CRM access has been temporarily disabled by management.
Please contact your administrator for reopening.</p>
<p class="small">RR Travels CRM · Secure Access</p>
</main>
</body>
</html>
HTML;

        return response($html, 503)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store');
    }
}
