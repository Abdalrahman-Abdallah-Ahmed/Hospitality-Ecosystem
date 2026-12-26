<?php

namespace App\Http\Controllers\Activities;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Requests\Generic\GenericStoreRequest;
use App\Http\Requests\Generic\GenericUpdateRequest;
use App\Http\Resources\ActivityCategoryResource;
use App\Models\ActivityCategory;
use App\Support\RequestRules\GenericQuery;

class ActivityCategoryController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(GenericIndexRequest $request)
    {
        $this->authorize('viewAny', ActivityCategory::class);

        $query = ActivityCategory::query();

        $activityCategories = GenericQuery::apply($query, $request);

        return apiResponse(__('Activity categories fetched successfully.'), 200, ActivityCategoryResource::collection($activityCategories));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(GenericStoreRequest $request)
    {
        $this->authorize('create', ActivityCategory::class);

        $validated = unsetAttributes($request->validated(), ['hotel_id']);

        $hotel = resolveHotel($request->user());
        if (! $hotel) {
            return apiResponse(__('You must belong to a hotel.'), 403);
        }

        $activityCategory = ActivityCategory::create([...$validated, 'hotel_id' => $hotel->id]);

        return apiResponse(__('Activity category created successfully.'), 201, ActivityCategoryResource::make($activityCategory));
    }

    /**
     * Display the specified resource.
     */
    public function show(ActivityCategory $activityCategory)
    {
        $this->authorize('view', $activityCategory);

        return apiResponse(__('Activity category fetched successfully.'), 200, ActivityCategoryResource::make($activityCategory));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(GenericUpdateRequest $request, ActivityCategory $activityCategory)
    {
        $this->authorize('update', $activityCategory);

        $validated = unsetAttributes($request->validated(), ['hotel_id']);

        $activityCategory->update($validated);

        return apiResponse(__('Activity category updated successfully.'), 200, ActivityCategoryResource::make($activityCategory));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(ActivityCategory $activityCategory)
    {
        $this->authorize('delete', $activityCategory);

        $activityCategory->delete();

        return apiResponse(__('Activity category deleted successfully.'), 200);
    }
}
