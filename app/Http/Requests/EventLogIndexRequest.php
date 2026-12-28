<?php

namespace App\Http\Requests;

use App\Enums\AiActivityCategory;
use App\Enums\AiAgentName;
use App\Http\Requests\Concerns\FiltersEventLog;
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
    use FiltersEventLog;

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
        $this->splitCommaLists(['actor_kind', 'event_type', 'ai_category']);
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
            ...$this->sharedRules(HistorySubjects::slugs()),
            'event_type.*' => [$inThisLog('event_type')],
            'ai_category' => ['nullable', 'array'],
            'ai_category.*' => [Rule::enum(AiActivityCategory::class)],
            'ai_agent' => ['nullable', Rule::enum(AiAgentName::class)],
            'ai_tool' => ['nullable', 'string', 'max:255', $inThisLog('ai_tool')],
            'ai_run_id' => ['nullable', 'uuid'],
            'conversation_id' => ['nullable', 'string', 'max:36'],
        ];
    }
}
