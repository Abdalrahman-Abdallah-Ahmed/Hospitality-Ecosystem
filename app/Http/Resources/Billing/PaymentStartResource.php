<?php

namespace App\Http\Resources\Billing;

use App\Models\PaymentAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What starting a checkout gives the owner (spec 036): the attempt and the
 * provider page to send them to, and whether it is an open page given back
 * (spec 038). Never the provider's session id.
 *
 * @property-read array{attempt: PaymentAttempt, reused: bool} $resource
 */
class PaymentStartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $attempt = $this->resource['attempt'];

        return [
            'attempt_id' => $attempt->id,
            'status' => $attempt->status->value,
            'checkout_url' => $attempt->checkout_url,
            'expires_at' => $attempt->expires_at?->toIso8601String(),
            'reused' => $this->resource['reused'],
        ];
    }
}
