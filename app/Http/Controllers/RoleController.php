<?php

namespace App\Http\Controllers;

use App\Http\Requests\RoleAssignmentRequest;
use App\Http\Requests\RoleDelegationRequest;
use App\Http\Requests\RoleRevocationRequest;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    public function __construct(private RoleService $roleService) {}

    public function store(RoleAssignmentRequest $request): JsonResponse
    {
        $this->ensureAdministrator($request->user());

        return response()->json([
            'data' => $this->roleService->assign($request->user(), $request->validated()),
        ], 201);
    }

    public function delegate(RoleDelegationRequest $request, RoleAssignment $roleAssignment): JsonResponse
    {
        $this->ensureAdministrator($request->user());
        $this->ensureEthiopiaAssignment($roleAssignment);

        return response()->json([
            'data' => $this->roleService->delegate(
                $request->user(),
                $roleAssignment,
                User::findOrFail($request->validated('target_user_id')),
                $request->validated('reason'),
                $request->validated('release_context'),
            ),
        ]);
    }

    public function expire(Request $request, RoleAssignment $roleAssignment): JsonResponse
    {
        $user = $request->user();
        $this->ensureAdministrator($user);
        $this->ensureEthiopiaAssignment($roleAssignment);

        return response()->json(['data' => $this->roleService->expire($user, $roleAssignment)]);
    }

    public function revoke(RoleRevocationRequest $request, RoleAssignment $roleAssignment): JsonResponse
    {
        $this->ensureAdministrator($request->user());
        $this->ensureEthiopiaAssignment($roleAssignment);

        return response()->json([
            'data' => $this->roleService->revoke(
                $request->user(),
                $roleAssignment,
                $request->validated('reason'),
                $request->validated('release_context'),
            ),
        ]);
    }

    private function ensureAdministrator(?User $user): void
    {
        abort_unless($user?->is_instance_admin === true, 403);
    }

    private function ensureEthiopiaAssignment(RoleAssignment $assignment): void
    {
        abort_unless($assignment->country_code === config('health_financing.instance.country_code'), 403);
    }
}
