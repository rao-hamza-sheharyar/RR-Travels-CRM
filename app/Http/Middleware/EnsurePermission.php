<?php

namespace App\Http\Middleware;

use App\Services\RbacService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $resource, string $action = 'read'): Response
    {
        if (! RbacService::can($request->user()?->role, $resource, $action)) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $request->user() ? 'Access restricted' : 'Unauthenticated.',
                ], $request->user() ? 403 : 401);
            }

            abort(403, 'You do not have permission to access this area.');
        }

        return $next($request);
    }
}
