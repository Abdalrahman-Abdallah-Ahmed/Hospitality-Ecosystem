<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\EventLogIndexRequest;
use App\Http\Resources\EventLogEntryResource;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\User;
use App\Support\Audit\EventLogFilters;
use App\Support\Audit\HistorySubjects;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Everything that happened in the hotel, in one list (spec 050). The history
 * of one record is HistoryController's.
 */
class EventLogController extends Controller
{
    /** Filters that are a column of the same name, matching any of the values. */
    private const COLUMNS = [
        'actor_kind', 'event_type', 'result', 'ai_category', 'ai_agent', 'ai_tool', 'ai_run_id', 'conversation_id',
    ];

    public function index(EventLogIndexRequest $request): JsonResponse
    {
        $hotel = $request->hotel();
        $timezone = $hotel->timezone ?: 'UTC';
        $filters = $request->validated();

        $query = EventLog::query()->where('hotel_id', $hotel->id);

        foreach (self::COLUMNS as $column) {
            if (! empty($filters[$column])) {
                $query->whereIn($column, (array) $filters[$column]);
            }
        }

        $page = $query
            // A person, or the person or guest the AI acted for. Naming the
            // types lets the actor index serve it.
            ->when($filters['actor_id'] ?? null, fn (Builder $query, string $id) => $query
                ->whereIn('actor_type', [(new User)->getMorphClass(), (new Guest)->getMorphClass()])
                ->where('actor_id', $id))
            ->when($filters['subject_type'] ?? null, fn (Builder $query, string $slug) => $query
                ->where('subject_type', (new (HistorySubjects::classFor($slug)))->getMorphClass()))
            ->when($filters['subject_id'] ?? null, fn (Builder $query, string $id) => $query->where('subject_id', $id))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->where('occurred_at', '>=', CarbonImmutable::parse($date, $timezone)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->where('occurred_at', '<=', CarbonImmutable::parse($date, $timezone)->endOfDay()->utc()))
            ->with('actor')
            ->orderByDesc('occurred_at')
            // Ids are UUIDv7, so entries of one instant keep the order they
            // were written in, and no page skips or repeats one.
            ->orderByDesc('id')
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
