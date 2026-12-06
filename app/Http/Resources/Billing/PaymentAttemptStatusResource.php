<?php

namespace App\Http\Resources\Billing;

use App\Enums\PaymentAttemptStatus;
use App\Models\PaymentAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where one payment attempt stands, for the screen the owner returns to from
 * the provider's page (spec 038, FR-008). The page link is given only while it
 * is still open. Never the provider's name, session or transaction ids.
 *
 * @mixin PaymentAttempt
 */
class PaymentAttemptStatusResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $open = $this->isOpen();

        return [
            'attempt_id' => $this->id,
            'order_id' => $this->order_id,
            'status' => $this->status->value,
            'failure_reason' => $this->failureText(),
            'order_paid' => $this->order->paid_at !== null,
            'checkout_url' => $open ? $this->checkout_url : null,
            'expires_at' => $open ? $this->expires_at?->toIso8601String() : null,
        ];
    }

    private function failureText(): ?string
    {
        if ($this->status !== PaymentAttemptStatus::FAILED) {
            return null;
        }

        if ($this->failure_reason === PaymentAttempt::PROVIDER_UNAVAILABLE) {
            return __('billing.payment_provider_unavailable');
        }

        return trim(__('billing.payment_attempt_failed').($this->failure_reason ? " ({$this->failure_reason})" : ''));
    }
}
