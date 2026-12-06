<?php

namespace App\Http\Resources\Billing;

use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\CheckoutSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What starting a checkout gives the owner (spec 036): the attempt and the
 * provider page to send them to. Never the provider's session id.
 *
 * @property-read array{attempt: PaymentAttempt, session: CheckoutSession} $resource
 */
class PaymentStartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $attempt = $this->resource['attempt'];
        $session = $this->resource['session'];

        return [
            'attempt_id' => $attempt->id,
            'status' => $attempt->status->value,
            'checkout_url' => $session->url,
            'expires_at' => $session->expiresAt?->toIso8601String(),
        ];
    }
}
