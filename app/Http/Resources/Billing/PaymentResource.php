<?php

namespace App\Http\Resources\Billing;

use App\Contracts\Billing\PaymentGateway;
use App\Enums\PaymentMethodKind;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment as the account's owner and admins see it (spec 036). Never the
 * provider name, its token, fees or the raw event (FR-028).
 *
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'order_kind' => $this->whenLoaded('order', fn () => $this->order->kind->value),
            'method' => $this->method->value,
            'reference' => $this->reference,
            'amount_minor' => $this->amount_minor,
            'currency' => $this->currency,
            'received_at' => $this->received_at->toIso8601String(),
            'receipt_url' => $this->method === PaymentMethodKind::GATEWAY ? app(PaymentGateway::class)->receiptUrl($this->resource) : null,
        ];
    }
}
