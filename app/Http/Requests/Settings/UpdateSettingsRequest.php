<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A settings section write (spec 039, contracts/settings-api.md). Only the
 * shape is checked here: each field's rules come from the catalogue, applied
 * by SettingsWriter, which knows the section and level.
 */
class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return apiAuth();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'values' => ['sometimes', 'array'],
            'reset' => ['sometimes', 'array', 'list'],
            'reset.*' => ['string'],
        ];
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        return (array) $this->input('values', []);
    }

    /** @return list<string> */
    public function resetKeys(): array
    {
        return array_values((array) $this->input('reset', []));
    }
}
