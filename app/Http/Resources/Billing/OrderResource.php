<?php

namespace App\Http\Resources\Billing;

use App\Models\Order;
use App\Models\OrderLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order with its lines (spec 034). Amounts in minor units of `currency`.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'currency' => $this->currency,
            'service_from' => $this->service_from->toIso8601String(),
            'service_to' => $this->service_to->toIso8601String(),
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn (OrderLine $line) => [
                'hotel_id' => $line->hotel_id,
                'hotel_name' => $line->hotel_name,
                'room_count' => $line->room_count,
                'band' => ['min_rooms' => $line->band_min_rooms, 'max_rooms' => $line->band_max_rooms],
                'fee_minor' => $line->fee_minor,
                'proration' => ['numerator' => $line->proration_numerator, 'denominator' => $line->proration_denominator],
                'net_minor' => $line->net_minor,
            ])),
            'net_minor' => $this->net_minor,
            'vat_rate' => $this->vat_rate,
            'vat_minor' => $this->vat_minor,
            'total_minor' => $this->total_minor,
            'paid_at' => $this->paid_at?->toIso8601String(),
            // Spec 036: when it falls overdue, and how it was paid.
            'due_at' => $this->due_at?->toIso8601String(),
            'overdue' => $this->isOverdue(),
            'payment' => $this->whenLoaded('payment', fn () => $this->payment ? PaymentResource::make($this->payment)->resolve($request) : null),
            'payment_in_progress' => (bool) ($this->payment_in_progress ?? false),
            'voids_order_id' => $this->voids_order_id,
            'topup' => $this->topup_terms,
            'reason' => $this->reason,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
