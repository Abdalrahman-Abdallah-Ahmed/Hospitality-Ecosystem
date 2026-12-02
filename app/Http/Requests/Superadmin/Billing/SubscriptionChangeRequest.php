<?php

namespace App\Http\Requests\Superadmin\Billing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The super admin's other changes to one subscription, each with a reason:
 * custom terms, clearing them, extending a trial, the trial hotel limit.
 */
class SubscriptionChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'bands' => ['sometimes', 'array', 'min:1'],
            'bands.*.min_rooms' => ['required_with:bands', 'integer', 'min:0'],
            'bands.*.max_rooms' => ['present_with:bands', 'nullable', 'integer', 'min:0'],
            'bands.*.fee_minor' => ['required_with:bands', 'integer', 'min:0'],
            'included_credits' => ['sometimes', 'integer', 'min:0'],
            'ends_at' => ['sometimes', 'date'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ];
    }
}
