<?php

namespace App\Http\Requests;

use App\Enums\ActorKind;
use App\Enums\AiActivityCategory;
use App\Enums\AiAgentName;
use App\Enums\EventResult;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Support\Audit\EventLogFilters;
use App\Support\Audit\HistorySubjects;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters for the unified activity log (spec 050). `actor_kind`, `event_type`
 * and `ai_category` take one value or several, comma-separated.
 */
class EventLogIndexRequest extends FormRequest
{
    private const LISTS = ['actor_kind', 'event_type', 'ai_category'];

    /**
     * Checked before the filters are: otherwise a refused caller could learn
     * what the log holds from the validation errors.
     */
    public function authorize(): bool
    {
        return $this->user()->can('browse', EventLog::class);
    }

    public function hotel(): Hotel
    {
        return resolveHotel($this->user()) ?? abort(403, __('You must belong to a hotel.'));
    }

    protected function prepareForValidation(): void
    {
        foreach (self::LISTS as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => array_values(array_filter(explode(',', $this->input($key))))]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $hotel = $this->hotel();
        // Looked up once for all the values sent.
        $inThisLog = fn (string $column) => function (string $attribute, mixed $value, Closure $fail) use ($hotel, $column): void {
            static $offered = [];
            $offered[$column] ??= EventLogFilters::offered($hotel, $column, array_filter((array) $this->input($column), 'is_string'));

            if (! in_array($value, $offered[$column], true)) {
                $fail(__('The :filter filter has no entries with that value.', ['filter' => $attribute]));
            }
        };

        return [
            'actor_id' => ['nullable', 'uuid'],
            'actor_kind' => ['nullable', 'array'],
            'actor_kind.*' => [Rule::enum(ActorKind::class)],
            'event_type' => ['nullable', 'array', 'max:50'],
            'event_type.*' => [$inThisLog('event_type')],
            'subject_type' => ['nullable', 'required_with:subject_id', Rule::in(HistorySubjects::slugs())],
            'subject_id' => ['nullable', 'uuid'],
            'result' => ['nullable', Rule::enum(EventResult::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'ai_category' => ['nullable', 'array'],
            'ai_category.*' => [Rule::enum(AiActivityCategory::class)],
            'ai_agent' => ['nullable', Rule::enum(AiAgentName::class)],
            'ai_tool' => ['nullable', 'string', 'max:255', $inThisLog('ai_tool')],
            'ai_run_id' => ['nullable', 'uuid'],
            'conversation_id' => ['nullable', 'string', 'max:36'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
