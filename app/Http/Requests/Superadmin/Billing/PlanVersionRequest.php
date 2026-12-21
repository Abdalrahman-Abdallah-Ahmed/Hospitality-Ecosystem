<?php

namespace App\Http\Requests\Superadmin\Billing;

use App\Enums\AiFeature;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A plan and its priced terms (spec 034). On create every price field is
 * required; on a new or edited version, any left out is copied from the
 * latest version. Since spec 044 a version also names its AI features and
 * its hotel and per-hotel room limits (null = no limit); since spec 045 it
 * has one monthly price for the whole account.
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
            // Spec 045: one price for the account. The old fields are refused, not ignored,
            // so a client that still sends them fails loudly.
            'price_minor' => [$required, 'integer', 'min:0'],
            'bands' => ['prohibited'],
            'max_rooms' => ['prohibited'],
            'ai_features' => ['sometimes', 'array'],
            'ai_features.*' => ['string', 'distinct', Rule::enum(AiFeature::class)],
            'max_hotels' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'max_rooms_per_hotel' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
