<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Requests\StaffRoleRequest;
use App\Http\Resources\StaffRoleResource;
use App\Models\StaffRole;
use App\Models\User;
use App\Notifications\AccessChangedNotification;
use App\Services\Notifications\StaffNotices;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;

class StaffRoleController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(GenericIndexRequest $request): JsonResponse
    {
        $this->authorize('viewAny', StaffRole::class);

        $staffRoles = GenericQuery::apply(StaffRole::withCount('users'), $request);

        return apiResponse(__('Staff roles fetched successfully.'), 200, StaffRoleResource::collection($staffRoles));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StaffRoleRequest $request): JsonResponse
    {
        $this->authorize('create', StaffRole::class);

        $hotel = resolveHotel($request->user());
        if (! $hotel) {
            return apiResponse(__('You must belong to a hotel.'), 403);
        }

        $staffRole = StaffRole::create([
            ...unsetAttributes($request->validated(), ['hotel_id']),
            'hotel_id' => $hotel->id,
        ]);

        return apiResponse(__('Staff role created successfully.'), 201, StaffRoleResource::make($staffRole->loadCount('users')));
    }

    /**
     * Display the specified resource.
     */
    public function show(StaffRole $staffRole): JsonResponse
    {
        $this->authorize('view', $staffRole);

        return apiResponse(__('Staff role fetched successfully.'), 200, StaffRoleResource::make($staffRole->loadCount('users')));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(StaffRoleRequest $request, StaffRole $staffRole, StaffNotices $notices): JsonResponse
    {
        $this->authorize('update', $staffRole);

        $staffRole->update(unsetAttributes($request->validated(), ['hotel_id']));

        // Each employee with the role is told their access changed (spec 037, N15).
        if ($staffRole->wasChanged('permissions')) {
            $staffRole->users()->each(fn (User $employee) => $notices->accessChanged($employee, $request->user(), AccessChangedNotification::PERMISSIONS_CHANGED, $staffRole));
        }

        return apiResponse(__('Staff role updated successfully.'), 200, StaffRoleResource::make($staffRole->loadCount('users')));
    }

    /**
     * Remove the specified resource from storage.
     *
     * A role still held by employees can't be deleted: they would silently
     * lose every permission (see User::permissions()). Reassign them first.
     */
    public function destroy(StaffRole $staffRole): JsonResponse
    {
        $this->authorize('delete', $staffRole);

        if ($staffRole->users()->exists()) {
            return apiResponse(__('This staff role is still assigned to employees. Reassign them before deleting it.'), 422);
        }

        $staffRole->delete();

        return apiResponse(__('Staff role deleted successfully.'), 200);
    }
}
