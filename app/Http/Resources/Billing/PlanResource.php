<?php

namespace App\Http\Resources\Billing;

use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A plan an account can choose, at its current version (spec 034). No credit
 * rates (FR-029a).
 *
 * @mixin Plan
 */
class PlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $version = $this->currentVersion;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'version' => $version->version,
            ...SubscriptionResource::publicTerms($version->only(['currency', 'included_credits', 'bands'])),
        ];
    }
}
