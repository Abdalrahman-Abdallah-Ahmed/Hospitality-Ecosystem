<?php

namespace App\Http\Requests\Superadmin;

use App\Http\Requests\Concerns\FiltersEventLog;
use App\Support\Audit\HistorySubjects;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filters for the platform log (spec 054). `actor_kind` and `event_type` take
 * one value or several, comma-separated. An action nobody has done yet is a
 * valid filter with no entries.
 */
class EventLogIndexRequest extends FormRequest
{
    use FiltersEventLog;

    /** The routes file's super_admin guard is the authorization, before this runs. */
    public function authorize(): bool
    {
        return apiAuth();
    }

    protected function prepareForValidation(): void
    {
        $this->splitCommaLists(['actor_kind', 'event_type']);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->sharedRules(HistorySubjects::platformSlugs()),
            'account_id' => ['nullable', 'uuid'],
            'event_type.*' => ['string', 'max:255'],
        ];
    }
}
