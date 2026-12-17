<?php

namespace App\Http\Requests;

use App\Models\AdvisorConversation;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Renaming an advisor chat (spec 043): one title, trimmed, 1 to 50 characters,
 * the same length an automatic title has.
 */
class AdvisorConversationUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Trimmed here so a title of spaces is empty and the length is of what is
     * kept, whatever the global middleware does.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('title'))) {
            $this->merge(['title' => trim($this->input('title'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:'.AdvisorConversation::TITLE_LENGTH],
        ];
    }
}
