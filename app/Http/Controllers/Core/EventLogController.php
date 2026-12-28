<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\EventLogIndexRequest;
use App\Http\Resources\EventLogEntryResource;
use App\Models\EventLog;
use App\Support\Audit\EventLogFilters;
use App\Support\Audit\EventLogQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Everything that happened in the hotel, in one list (spec 050). The history
 * of one record is HistoryController's.
 */
class EventLogController extends Controller
{
    public function index(EventLogIndexRequest $request): JsonResponse
    {
        $hotel = $request->hotel();

        $page = EventLogQuery::apply(EventLog::query()->where('hotel_id', $hotel->id), $request->validated(), $hotel->timezone ?: 'UTC')
            ->with('actor')
            ->paginate($request->integer('per_page', 25))
            ->withQueryString();

        return apiResponse(__('Activity log fetched successfully.'), 200, EventLogEntryResource::collection($page));
    }

    /**
     * The choices of each filter, so a client keeps no copy of its own. Not a
     * model, so the body is a plain array.
     */
    public function filters(Request $request): JsonResponse
    {
        $this->authorize('browse', EventLog::class);

        $hotel = resolveHotel($request->user())
            ?? abort(403, __('You must belong to a hotel.'));

        return apiResponse(__('Activity log filters fetched successfully.'), 200, EventLogFilters::choices($hotel));
    }
}
