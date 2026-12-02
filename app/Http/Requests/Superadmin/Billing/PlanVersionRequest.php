<?php

namespace App\Http\Requests\Superadmin\Billing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A plan and its priced terms (spec 034). On create every price field is
 * required; on a new or edited version, any left out is copied from the
 * latest version. Band rules (FR-002) are checked by the catalogue.
 */
class PlanVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->routeIs('*.plans.store') || ($this->isMethod('post') && $this->route('plan') === null);
        $required = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$creating ? 'required' : 'prohibited', 'string', 'max:50', 'alpha_dash', 'unique:plans,code'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'currency' => [$required, 'string', 'size:3', 'uppercase'],
            'included_credits' => [$required, 'integer', 'min:0'],
            'credit_rate_set_id' => [$required, 'uuid', 'exists:credit_rate_sets,id'],
            'bands' => [$required, 'array', 'min:1'],
            'bands.*.min_rooms' => ['required_with:bands', 'integer', 'min:0'],
            'bands.*.max_rooms' => ['present_with:bands', 'nullable', 'integer', 'min:0'],
            'bands.*.fee_minor' => ['required_with:bands', 'integer', 'min:0'],
        ];
    }
}
