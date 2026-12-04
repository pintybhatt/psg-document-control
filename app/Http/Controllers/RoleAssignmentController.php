<?php

namespace App\Http\Controllers;

use App\Authorization\AccessControl;
use App\Authorization\ManageRoles;
use App\Http\Requests\AssignRoleRequest;
use App\Http\Requests\RbacScopeRequest;
use App\Http\Resources\RoleAssignmentResource;
use App\Http\TableSort;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class RoleAssignmentController extends Controller
{
    public function index(RbacScopeRequest $request, AccessControl $access): AnonymousResourceCollection
    {
        $scope = $request->scopeContext();
        $access->authorize($request->user(), 'assignments.view', $scope);

        $query = UserRoleAssignment::query()->whereHas('scope', fn ($query) => $query->where('scope_key', $scope->scope_key))->with(['user', 'role', 'scope']);
        $role = TableSort::localizedText('roles.name_en', 'roles.name_lo', $request->input('language') === 'lo');
        TableSort::apply($query, $request, [
            'user_name' => '(SELECT name FROM users WHERE users.id = user_role_assignments.user_id)',
            'role_name' => "(SELECT {$role} FROM roles WHERE roles.id = user_role_assignments.role_id)",
            'status' => 'active',
        ]);

        return RoleAssignmentResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 10)));
    }

    public function store(AssignRoleRequest $request, ManageRoles $manager): RoleAssignmentResource
    {
        $assignment = $manager->assign($request->user(), $request->scopeContext(), User::query()->findOrFail($request->validated('user_id')), Role::query()->findOrFail($request->validated('role_id')), $request->boolean('confirm_global'));

        return new RoleAssignmentResource($assignment);
    }

    public function destroy(RbacScopeRequest $request, string $assignment, ManageRoles $manager): Response
    {
        $scope = $request->scopeContext();
        $assignment = UserRoleAssignment::query()->where('scope_id', $scope->id)->whereKey($assignment)->first();
        abort_if($assignment === null, 404);
        $manager->revoke($request->user(), $scope, $assignment);

        return response()->noContent();
    }
}
