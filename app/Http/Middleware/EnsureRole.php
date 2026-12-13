<?php

namespace App\Http\Middleware;

use App\Services\RbacService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        $userRole = RbacService::normalizeRole($user?->role);
        $allowedRoles = array_map([RbacService::class, 'normalizeRole'], $roles);

        if (! $userRole || ($userRole !== 'Super Admin' && ! in_array($userRole, $allowedRoles, true))) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $user ? 'Access restricted' : 'Unauthenticated.',
                ], $user ? 403 : 401);
            }

            abort(403, 'You do not have permission to access this area.');
        }

        return $next($request);
    }
}
