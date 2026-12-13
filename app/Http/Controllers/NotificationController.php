<?php

namespace App\Http\Controllers;

use App\Models\RealtimeNotification;
use App\Services\AuditLogger;
use App\Services\NotificationEngine;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    public function __construct(private AuditLogger $audit, private NotificationEngine $notifications) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $visibleRoles = in_array($user->role, ['Super Admin', 'Admin'], true)
            ? RbacService::roles()
            : [$user->role];

        return response()->json(RealtimeNotification::query()
            ->where(function ($query) use ($user, $visibleRoles): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function ($inner) use ($visibleRoles): void {
                        $inner->whereNull('user_id')
                            ->where(function ($roleQuery) use ($visibleRoles): void {
                                $roleQuery->whereNull('role')
                                    ->orWhereIn('role', $visibleRoles);
                            });
                    });
            })
            ->orderByDesc('created_at')
            ->limit(100)
            ->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'role' => ['nullable', 'string', 'max:40', Rule::in(RbacService::roles())],
            'event_key' => ['nullable', 'string', 'max:80'],
            'type' => ['required', 'string', 'max:40'],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string'],
            'link' => ['nullable', 'string', 'max:160'],
        ]);

        $notification = $this->notifications->notify($data);
        $this->audit->log($request, 'notification.created', RealtimeNotification::class, $notification->id, null, $notification->toArray());

        return response()->json($notification, 201);
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = RealtimeNotification::findOrFail($id);
        $notification->update(['read_at' => now()]);

        return response()->json($notification);
    }
}
