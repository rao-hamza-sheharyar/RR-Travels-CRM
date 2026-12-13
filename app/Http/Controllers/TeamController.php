<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class TeamController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $includeHidden = $request->boolean('include_hidden_users') && $request->user()?->role === 'Super Admin';

        $query = User::query()
            ->select('id', 'name', 'email', 'phone', 'role', 'subscription', 'status', 'must_change_password', 'created_at', 'updated_at');

        if (! $includeHidden) {
            $query->where('email', 'not like', '%@rrtravels.local')
                ->where(fn ($nested) => $nested->whereNull('status')->orWhere('status', 'Active'));
        }

        return response()->json($query->orderBy('name')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:60'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', Rule::in(RbacService::roles())],
            'subscription' => ['required', Rule::in(['active', 'pending'])],
            'status' => ['required', Rule::in(['Active', 'Paused'])],
        ]);

        $this->authorizeRoleChange($request, $data['role']);

        $user = User::create([
            ...$data,
            'email' => strtolower($data['email']),
            'password' => Hash::make($data['password']),
        ]);

        $this->audit->log($request, 'team.created', User::class, $user->id, null, $user->only(['name', 'email', 'role', 'status']));

        return response()->json($user->only(['id', 'name', 'email', 'phone', 'role', 'subscription', 'status', 'created_at', 'updated_at']), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $old = $user->only(['name', 'email', 'phone', 'role', 'subscription', 'status']);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'email' => ['sometimes', 'email', 'max:160', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:60'],
            'password' => ['nullable', 'string', 'min:8'],
            'role' => ['sometimes', Rule::in(RbacService::roles())],
            'subscription' => ['sometimes', Rule::in(['active', 'pending'])],
            'status' => ['sometimes', Rule::in(['Active', 'Paused'])],
        ]);

        if (array_key_exists('role', $data)) {
            $this->authorizeRoleChange($request, $data['role'], $user);
        }

        if (array_key_exists('email', $data)) {
            $data['email'] = strtolower($data['email']);
        }

        if (! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $user->update($data);
        $this->audit->log($request, 'team.updated', User::class, $user->id, $old, $user->only(['name', 'email', 'phone', 'role', 'subscription', 'status']));

        return response()->json($user->only(['id', 'name', 'email', 'phone', 'role', 'subscription', 'status', 'created_at', 'updated_at']));
    }

    private function authorizeRoleChange(Request $request, string $role, ?User $target = null): void
    {
        $actorRole = $request->user()?->role;

        if ($actorRole === 'Super Admin') {
            return;
        }

        if ($role === 'Super Admin' || $target?->role === 'Super Admin') {
            abort(403, 'Only Super Admin can manage Super Admin users.');
        }
    }
}
