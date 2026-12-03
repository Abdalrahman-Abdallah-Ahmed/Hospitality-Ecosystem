<?php

namespace App\Http\Resources\Billing;

use App\Enums\MeterFeature;
use App\Models\CreditEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of the account's credit history (spec 035). Credits only: the rate
 * and rate set stay with super admins (FR-029); Superadmin\Billing\
 * CreditEntryDetailResource adds them, with the meter event and actor.
 *
 * @mixin CreditEntry
 */
class CreditEntryResource extends JsonResource
{
    protected bool $details = false;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'credits' => $this->credits,
            'feature_code' => $this->feature_code,
            'label' => $this->feature_code ? MeterFeature::tryFrom($this->feature_code)?->label() : null,
            'quantity' => $this->quantity,
            'hotel_id' => $this->hotel_id,
            'hotel_name' => $this->whenLoaded('hotel', fn () => $this->hotel?->name),
            'grant' => $this->whenLoaded('grant', fn () => $this->grant ? [
                'id' => $this->grant->id,
                'source' => $this->grant->source->value,
                'expires_at' => $this->grant->expires_at->toIso8601String(),
            ] : null),
            'reason' => $this->reason,
            'occurred_at' => $this->occurred_at->toIso8601String(),
            ...($this->details ? [
                'rate' => $this->rate,
                'credit_rate_set_id' => $this->credit_rate_set_id,
                'meter_event_id' => $this->meter_event_id,
                'actor_id' => $this->actor_id,
            ] : []),
        ];
    }
}
