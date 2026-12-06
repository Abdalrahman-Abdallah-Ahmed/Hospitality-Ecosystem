<?php

namespace App\Http\Resources\Superadmin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account as a super admin sees it. Contract fields are neither shown nor
 * accepted in this version.
 */
class AccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'country_code' => $this->country_code,
            'default_currency' => $this->default_currency,
            'default_timezone' => $this->default_timezone,
            'hotels_count' => (int) $this->hotels_count,
            'users_count' => (int) $this->users_count,
            'suspended_at' => $this->suspended_at,
            'suspended_by' => $this->suspended_by,
            'suspended_reason' => $this->suspended_reason,
            // A summary; the full view is GET /accounts/{account}/subscription (spec 034).
            'subscription' => $this->whenLoaded('subscription', fn () => $this->subscription ? [
                'state' => $this->subscription->state->value,
                'plan_code' => $this->subscription->planVersion?->plan->code,
                'trial_ends_at' => $this->subscription->trial_ends_at,
                'has_custom_terms' => $this->subscription->has_custom_terms,
                // Billing standing (spec 036), separate from the manual suspended_* fields above.
                'grace_ends_at' => $this->subscription->grace_ends_at,
                'billing_suspended_at' => $this->subscription->billing_suspended_at,
            ] : null),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
