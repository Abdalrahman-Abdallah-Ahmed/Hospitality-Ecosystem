<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class ChoosePlanRequest extends FormRequest
{
    /** Only the owner changes the plan (FR-017), refused before any validation. */
    public function authorize(): bool
    {
        $subscription = $this->user()?->account()?->subscription;

        return $subscription !== null && $this->user()->can('change', $subscription);
    }

    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'uuid', 'exists:plans,id'],
        ];
    }
}
