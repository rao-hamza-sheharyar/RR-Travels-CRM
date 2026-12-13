<?php

namespace App\Http\Controllers;

use App\Services\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RbacController extends Controller
{
    public function matrix(Request $request): JsonResponse
    {
        return response()->json([
            'roles' => RbacService::roles(),
            'modules' => RbacService::MODULES,
            'current_role' => $request->user()?->role,
            'current_access' => RbacService::moduleAccess($request->user()?->role),
            'matrix' => RbacService::matrix(),
        ]);
    }
}
