<?php

namespace App\Support\Audit;

use App\Models\EventLog;
use App\Models\Guest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The filters and order a hotel's log and the platform's share. The caller
 * decides which entries it starts from.
 */
class EventLogQuery
{
    /** Filters that are a column of the same name, matching any of the values. */
    private const COLUMNS = [
        'actor_kind', 'event_type', 'result', 'ai_category', 'ai_agent', 'ai_tool', 'ai_run_id', 'conversation_id',
    ];

    /**
     * @param  Builder<EventLog>  $query
     * @param  array<string, mixed>  $filters  validated
     * @param  string  $timezone  whose days `from` and `to` are
     * @return Builder<EventLog>
     */
    public static function apply(Builder $query, array $filters, string $timezone): Builder
    {
        foreach (self::COLUMNS as $column) {
            if (! empty($filters[$column])) {
                $query->whereIn($column, (array) $filters[$column]);
            }
        }

        return $query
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
            ->orderByDesc('occurred_at')
            // Ids are UUIDv7, so entries of one instant keep the order they
            // were written in, and no page skips or repeats one.
            ->orderByDesc('id');
    }
}
