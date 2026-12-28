<?php

namespace App\Support\Audit;

use App\Enums\ActorKind;
use App\Enums\AiActivityCategory;
use App\Enums\AiAgentName;
use App\Enums\EventResult;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\User;
use App\Support\Localization\Labels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the unified log can be filtered by (spec 050, FR-009). Fixed sets come
 * from the enums; actions, tools and staff are those in the hotel's own log.
 */
class EventLogFilters
{
    /**
     * @return array<string, mixed>
     */
    public static function choices(Hotel $hotel): array
    {
        $eventTypes = self::distinct($hotel, 'event_type');
        $subjectTypes = HistorySubjects::slugs();

        return [
            'actors' => self::actors($hotel),
            'actor_kinds' => array_column(ActorKind::cases(), 'value'),
            'event_types' => $eventTypes,
            'subject_types' => $subjectTypes,
            'results' => array_column(EventResult::cases(), 'value'),
            'ai_categories' => array_column(AiActivityCategory::cases(), 'value'),
            'ai_agents' => array_map(fn (AiAgentName $agent) => ['value' => $agent->value, 'label' => $agent->label()], AiAgentName::cases()),
            'ai_tools' => self::distinct($hotel, 'ai_tool'),
            // The same codes with their names in the reader's language (spec 053).
            'labels' => self::labels($eventTypes, $subjectTypes),
        ];
    }

    /**
     * The same for the platform's own log (spec 054). No AI and no import
     * writes a platform event, and accounts have a list of their own.
     *
     * @return array<string, mixed>
     */
    public static function platformChoices(): array
    {
        $entries = EventLog::query()->where('is_platform', true);
        $eventTypes = $entries->clone()->distinct()->orderBy('event_type')->pluck('event_type')->all();
        $subjectTypes = HistorySubjects::platformSlugs();
        $actorIds = $entries->clone()->where('actor_type', (new User)->getMorphClass())->distinct()->pluck('actor_id')->all();

        return [
            'actors' => self::named($actorIds, $entries),
            'actor_kinds' => [ActorKind::USER->value, ActorKind::SYSTEM->value],
            'event_types' => $eventTypes,
            'subject_types' => $subjectTypes,
            'results' => array_column(EventResult::cases(), 'value'),
            'labels' => self::labels($eventTypes, $subjectTypes),
        ];
    }

    /**
     * @param  list<string>  $eventTypes
     * @param  list<string>  $subjectTypes
     * @return array<string, mixed>
     */
    private static function labels(array $eventTypes, array $subjectTypes): array
    {
        return [
            'event_types' => (object) array_combine($eventTypes, array_map(Labels::event(...), $eventTypes)),
            'subject_types' => array_combine($subjectTypes, array_map(Labels::subject(...), $subjectTypes)),
        ];
    }

    /**
     * Which of these actions or tools the hotel's log holds.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    public static function offered(Hotel $hotel, string $column, array $values): array
    {
        return EventLog::query()->where('hotel_id', $hotel->id)->whereIn($column, $values)->distinct()->pluck($column)->all();
    }

    /**
     * The distinct values of one column, found by jumping along its index from
     * value to value, so the cost follows the number of values, not of rows.
     * `$column` is never input.
     *
     * @return list<string>
     */
    private static function distinct(Hotel $hotel, string $column, string $extra = '', array $bindings = []): array
    {
        $where = "hotel_id = ? {$extra}";

        $rows = DB::select(
            "WITH RECURSIVE t AS (
                (SELECT {$column} AS v FROM event_log WHERE {$where} AND {$column} IS NOT NULL ORDER BY {$column} LIMIT 1)
                UNION ALL
                SELECT (SELECT {$column} FROM event_log WHERE {$where} AND {$column} > t.v ORDER BY {$column} LIMIT 1)
                FROM t WHERE t.v IS NOT NULL
            )
            SELECT v FROM t WHERE v IS NOT NULL",
            [$hotel->id, ...$bindings, $hotel->id, ...$bindings],
        );

        return array_column($rows, 'v');
    }

    /**
     * Staff with at least one entry.
     *
     * @return list<array{id: string, name: string}>
     */
    private static function actors(Hotel $hotel): array
    {
        $ids = self::distinct($hotel, 'actor_id', 'AND actor_type = ?', [(new User)->getMorphClass()]);

        return self::named($ids, EventLog::query()->where('hotel_id', $hotel->id));
    }

    /**
     * These users by name, the latest stored in `$entries` for someone since
     * deleted, so they can still be picked.
     *
     * @param  list<string>  $ids
     * @param  Builder<EventLog>  $entries
     * @return list<array{id: string, name: string}>
     */
    private static function named(array $ids, Builder $entries): array
    {
        $names = User::query()->whereKey($ids)->pluck('name', 'id');

        $names = $names->union($entries->clone()
            ->where('actor_type', (new User)->getMorphClass())
            ->whereIn('actor_id', array_values(array_diff($ids, $names->keys()->all())))
            ->whereNotNull('actor_name')
            ->selectRaw('DISTINCT ON (actor_id) actor_id, actor_name')
            ->orderBy('actor_id')
            ->orderByDesc('occurred_at')
            ->toBase()
            ->pluck('actor_name', 'actor_id'));

        return collect($ids)
            ->map(fn (string $id) => ['id' => $id, 'name' => $names[$id] ?? null])
            ->filter(fn (array $actor) => $actor['name'] !== null)
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
