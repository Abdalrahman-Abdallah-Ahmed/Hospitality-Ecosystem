<?php

namespace App\Http\Controllers\Core;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\StaffRole;
use App\Support\Localization\Labels;
use Illuminate\Http\JsonResponse;

class PermissionController extends Controller
{
    /**
     * Every permission an admin can put in a staff role, grouped by resource,
     * plus what an employee without a role gets — everything a role editor
     * needs to render.
     */
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', StaffRole::class);

        $groups = collect(Permission::cases())
            ->groupBy(fn (Permission $permission) => $permission->group())
            ->map(fn ($permissions, string $group) => [
                'group' => $group,
                'label' => Labels::permissionGroup($group),
                'permissions' => $permissions->map(fn (Permission $permission) => [
                    'value' => $permission->value,
                    'action' => $permission->action(),
                    'label' => Labels::permission($permission),
                ])->values(),
            ])
            ->values();

        return apiResponse(__('Permissions fetched successfully.'), 200, [
            'groups' => $groups,
            'employee_defaults' => array_map(
                fn (Permission $permission) => $permission->value,
                Permission::employeeDefaults(),
            ),
        ]);
    }
}
