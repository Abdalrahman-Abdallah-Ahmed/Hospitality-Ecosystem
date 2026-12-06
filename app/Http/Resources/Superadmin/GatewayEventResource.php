<?php

namespace App\Http\Resources\Superadmin;

use App\Models\GatewayEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A received provider event (spec 036). Super admins only; the raw payload
 * only on the single-event view.
 *
 * @mixin GatewayEvent
 */
class GatewayEventResource extends JsonResource
{
    public bool $withPayload = false;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'provider_event_id' => $this->provider_event_id,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'account_id' => $this->hotel_group_id,
            'order_id' => $this->order_id,
            'payment_attempt_id' => $this->payment_attempt_id,
            'payment_id' => $this->payment_id,
            'amount_minor' => $this->amount_minor,
            'currency' => $this->currency,
            'provider_reference' => $this->provider_reference,
            'failure_reason' => $this->failure_reason,
            'error' => $this->error,
            'received_at' => $this->received_at->toIso8601String(),
            'processed_at' => $this->processed_at?->toIso8601String(),
            'payload' => $this->when($this->withPayload, fn () => $this->payload),
        ];
    }
}
