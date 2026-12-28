<?php

namespace App\Http\Requests\Concerns;

use App\Enums\ActorKind;
use App\Enums\EventResult;
use Illuminate\Validation\Rule;

/**
 * The filters a hotel's log and the platform's share: what EventLogQuery reads,
 * validated once. Some take one value or several, comma-separated.
 */
trait FiltersEventLog
{
    /**
     * @param  list<string>  $keys
     */
    protected function splitCommaLists(array $keys): void
    {
        foreach ($keys as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => array_values(array_filter(explode(',', $this->input($key))))]);
            }
        }
    }

    /**
     * @param  list<string>  $subjectTypes
     * @return array<string, mixed>
     */
    protected function sharedRules(array $subjectTypes): array
    {
        return [
            'actor_id' => ['nullable', 'uuid'],
            'actor_kind' => ['nullable', 'array'],
            'actor_kind.*' => [Rule::enum(ActorKind::class)],
            'event_type' => ['nullable', 'array', 'max:50'],
            'subject_type' => ['nullable', 'required_with:subject_id', Rule::in($subjectTypes)],
            'subject_id' => ['nullable', 'uuid'],
            'result' => ['nullable', Rule::enum(EventResult::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
