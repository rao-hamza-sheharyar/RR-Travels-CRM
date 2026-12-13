<?php

namespace App\Http\Middleware;

use App\Services\AuditLogger;
use App\Services\RbacService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuditAdminAction
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            in_array(RbacService::normalizeRole($request->user()?->role), ['Super Admin', 'Admin'], true)
            && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            && $response->getStatusCode() < 400
        ) {
            $this->audit->log($request, 'admin.action', 'route', null, null, [
                'method' => $request->method(),
                'route' => $request->route()?->uri(),
                'status_code' => $response->getStatusCode(),
            ]);
        }

        return $response;
    }
}
