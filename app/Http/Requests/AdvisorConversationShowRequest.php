<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Opening an advisor chat (spec 043): the latest messages, or the ones before
 * the message the screen already shows first. No page numbers: they count from
 * the newest message, so a new one would move every page.
 */
class AdvisorConversationShowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'before' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
