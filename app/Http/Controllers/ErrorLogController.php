<?php

namespace App\Http\Controllers;

use App\Models\CrmErrorLog;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ErrorLogController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $query = CrmErrorLog::query()->orderByDesc('created_at');

        if ($request->boolean('unresolved')) {
            $query->whereNull('resolved_at');
        }

        if ($request->filled('source')) {
            $query->where('source', $request->string('source'));
        }

        return response()->json($query->limit(200)->get());
    }

    public function storeClientError(Request $request): JsonResponse
    {
        $recentErrors = CrmErrorLog::query()
            ->where('source', 'frontend')
            ->where('ip_address', $request->ip())
            ->where('created_at', '>=', Carbon::now()->subMinute())
            ->count();

        if ($recentErrors >= 20) {
            return response()->json([
                'stored' => false,
                'rate_limited' => true,
                'message' => 'Client error logging temporarily throttled.',
            ], 202);
        }

        $data = $request->validate([
            'message' => ['required', 'string', 'max:5000'],
            'route' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'string', 'max:500'],
            'stack_trace' => ['nullable', 'string', 'max:20000'],
            'context' => ['nullable', 'array'],
        ]);

        $error = CrmErrorLog::create([
            'user_id' => $request->user()?->id,
            'source' => 'frontend',
            'level' => 'error',
            'exception_class' => 'BrowserError',
            'message' => $data['message'],
            'method' => $request->method(),
            'route' => $data['route'] ?? null,
            'url' => $data['url'] ?? $request->headers->get('referer'),
            'ip_address' => $request->ip(),
            'browser' => substr((string) $request->userAgent(), 0, 255),
            'stack_trace' => $data['stack_trace'] ?? null,
            'context' => $data['context'] ?? null,
        ]);

        return response()->json(['stored' => true, 'id' => $error->id], 201);
    }

    public function resolve(Request $request, int $id): JsonResponse
    {
        $error = CrmErrorLog::query()->findOrFail($id);
        $old = $error->toArray();
        $error->forceFill(['resolved_at' => now()])->save();

        $this->audit->log($request, 'error.resolved', CrmErrorLog::class, $error->id, $old, $error->fresh()->toArray());

        return response()->json($error->fresh());
    }
}
