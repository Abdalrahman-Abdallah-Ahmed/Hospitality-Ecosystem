<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Superadmin\EventLogIndexRequest;
use App\Http\Resources\Superadmin\EventLogEntryResource;
use App\Models\EventLog;
use App\Support\Audit\EventLogFilters;
use App\Support\Audit\EventLogQuery;
use Illuminate\Http\JsonResponse;

/**
 * What happened on the platform itself, across accounts (spec 054): super
 * admin actions and sign-ins, support sessions and billing. A hotel's own
 * events are never here; those are read by impersonating one of its admins.
 */
class EventLogController extends Controller
{
    public function index(EventLogIndexRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $query = EventLog::query()
            ->where('is_platform', true)
            ->when($filters['account_id'] ?? null, fn ($query, string $id) => $query->where('hotel_group_id', $id))
            ->with('account:id,name');

        $page = EventLogQuery::apply($query, $filters, 'UTC')
            ->paginate($request->integer('per_page', 25))
            ->withQueryString();

        return apiResponse(__('Activity log fetched successfully.'), 200, EventLogEntryResource::collection($page));
    }

    /** The choices of each filter. Not a model, so the body is a plain array. */
    public function filters(): JsonResponse
    {
        return apiResponse(__('Activity log filters fetched successfully.'), 200, EventLogFilters::platformChoices());
    }
}
