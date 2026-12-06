<?php

namespace App\Http\Resources\Superadmin;

use App\Models\PaymentAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A gateway payment attempt (spec 036). Super admins only.
 *
 * @mixin PaymentAttempt
 */
class PaymentAttemptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'provider' => $this->provider,
            'trigger' => $this->trigger->value,
            'status' => $this->status->value,
            'provider_session_id' => $this->provider_session_id,
            'checkout_url' => $this->checkout_url,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'failure_reason' => $this->failure_reason,
            'started_by' => $this->started_by,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
