<?php

namespace App\Http\Controllers\Tasks;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Requests\Generic\GenericStoreRequest;
use App\Http\Requests\Generic\GenericUpdateRequest;
use App\Http\Resources\TaskCategoryResource;
use App\Models\TaskCategory;
use App\Support\Localization\Words;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;

class TaskCategoryController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(GenericIndexRequest $request)
    {
        $this->authorize('viewAny', TaskCategory::class);

        $query = TaskCategory::with(['hotel', 'team']);

        $taskCategories = GenericQuery::apply($query, $request);

        return apiResponse(__('Task categories fetched successfully.'), 200, TaskCategoryResource::collection($taskCategories));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(GenericStoreRequest $request): JsonResponse
    {
        $this->authorize('create', TaskCategory::class);

        $validated = unsetAttributes($request->validated(), ['hotel_id']);

        $hotel = resolveHotel($request->user());
        if (! $hotel) {
            return apiResponse(__('You must belong to a hotel.'), 403);
        }

        $invalidRelation = invalidRelation($hotel, [
            'teams' => $validated['team_id'] ?? null,
        ]);

        if ($invalidRelation) {
            return apiResponse(Words::notYours($invalidRelation), 403);
        }

        $taskCategory = TaskCategory::create([...$validated, 'hotel_id' => $hotel->id]);

        return apiResponse(__('Task category created successfully.'), 201, TaskCategoryResource::make($taskCategory->load(['hotel', 'team'])));
    }

    /**
     * Display the specified resource.
     */
    public function show(TaskCategory $taskCategory): JsonResponse
    {
        $this->authorize('view', $taskCategory);

        return apiResponse(__('Task category fetched successfully.'), 200, TaskCategoryResource::make($taskCategory->load(['hotel', 'team'])));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(GenericUpdateRequest $request, TaskCategory $taskCategory): JsonResponse
    {
        $this->authorize('update', $taskCategory);

        $validated = unsetAttributes($request->validated(), ['hotel_id']);

        $invalidRelation = invalidRelation($taskCategory->hotel, [
            'teams' => $validated['team_id'] ?? null,
        ]);

        if ($invalidRelation) {
            return apiResponse(Words::notYours($invalidRelation), 403);
        }

        $taskCategory->update($validated);

        return apiResponse(__('Task category updated successfully.'), 200, TaskCategoryResource::make($taskCategory->load(['hotel', 'team'])));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(TaskCategory $taskCategory)
    {
        $this->authorize('delete', $taskCategory);
        $taskCategory->delete();

        return apiResponse(__('Task category deleted successfully.'), 200);
    }
}
