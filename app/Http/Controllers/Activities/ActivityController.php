<?php

namespace App\Http\Controllers\Activities;

use App\Enums\ExportFormat;
use App\Http\Controllers\Concerns\ExportsLists;
use App\Http\Controllers\Controller;
use App\Http\Requests\Generic\GenericExportRequest;
use App\Http\Requests\Generic\GenericIndexRequest;
use App\Http\Requests\StoreActivityRequest;
use App\Http\Requests\UpdateActivityRequest;
use App\Http\Resources\ActivityImpactResource;
use App\Http\Resources\ActivityResource;
use App\Models\Activity;
use App\Services\ActivityBookings;
use App\Support\Export\ActivitiesExport;
use App\Support\Localization\Words;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ActivityController extends Controller
{
    use ExportsLists;

    public function __construct(private readonly ActivityBookings $bookings) {}

    /**
     * Display a listing of the resource.
     */
    public function index(GenericIndexRequest $request)
    {
        $this->authorize('viewAny', Activity::class);

        $activities = GenericQuery::paginate($this->listQuery($request), $request);

        return apiResponse(__('Activities fetched successfully.'), 200, ActivityResource::collection($activities));
    }

    /**
     * The filtered, sorted list without pagination. Shared by index() and
     * export(), so an export holds exactly what the list shows.
     */
    private function listQuery(GenericIndexRequest $request): Builder
    {
        return GenericQuery::query(Activity::with('category'), $request);
    }

    /**
     * Download the activity catalogue as Excel, CSV or SQL, filtered and sorted exactly
     * as the list is (spec 021).
     */
    public function export(GenericExportRequest $request)
    {
        return $this->exportList('activities', Activity::class, $this->listQuery($request), $request,
            fn (Builder $query, ExportFormat $format) => new ActivitiesExport($query, $format));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreActivityRequest $request)
    {
        $this->authorize('create', Activity::class);

        $validated = unsetAttributes($request->validated(), ['hotel_id']);

        $hotel = resolveHotel($request->user());
        if (! $hotel) {
            return apiResponse(__('You must belong to a hotel.'), 403);
        }

        $invalidRelation = invalidRelation($hotel, [
            'activityCategories' => $validated['category_id'] ?? null,
        ]);

        if ($invalidRelation) {
            return apiResponse(Words::notYours($invalidRelation), 403);
        }

        $activity = Activity::create([...$validated, 'hotel_id' => $hotel->id]);

        return apiResponse(__('Activity created successfully.'), 201, ActivityResource::make($activity->load('category')));
    }

    /**
     * Display the specified resource.
     */
    public function show(Activity $activity)
    {
        $this->authorize('view', $activity);

        return apiResponse(__('Activity fetched successfully.'), 200, ActivityResource::make($activity->load('category')));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateActivityRequest $request, Activity $activity)
    {
        $this->authorize('update', $activity);

        $validated = unsetAttributes($request->validated(), ['hotel_id']);

        $invalidRelation = invalidRelation($activity->hotel, [
            'activityCategories' => $validated['category_id'] ?? null,
        ]);

        if ($invalidRelation) {
            return apiResponse(Words::notYours($invalidRelation), 403);
        }

        // Staff see which bookings no longer fit; nothing about them changes (spec 048).
        DB::transaction(function () use ($activity, $validated) {
            $activity->update($validated);
            $activity->impact = $this->bookings->noLongerFitting($activity);
        });

        return apiResponse(__('Activity updated successfully.'), 200, ActivityResource::make($activity->load('category')));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Activity $activity)
    {
        $this->authorize('delete', $activity);

        $impact = DB::transaction(function () use ($activity) {
            $activity->delete();

            return $this->bookings->noLongerFitting($activity);
        });

        return apiResponse(__('Activity deleted successfully.'), 200, ['affected_bookings' => ActivityImpactResource::make($impact)]);
    }
}
