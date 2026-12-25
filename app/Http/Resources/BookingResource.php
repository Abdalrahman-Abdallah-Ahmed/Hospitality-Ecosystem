<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BookingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Loaded only while sales are on: Booking::paymentRelation(). Anyone who
        // sees the booking sees that it is paid; the sale itself needs its own
        // permission (spec 049).
        $showsPayment = $this->resource->relationLoaded('activeSale');

        return [
            'id' => $this->id,
            'hotel_id' => $this->hotel_id,
            'guest_id' => $this->guest_id,
            'stay_id' => $this->stay_id,
            'reservation_id' => $this->reservation_id,
            'activity_id' => $this->activity_id,
            'recommendation_id' => $this->recommendation_id,
            'reference' => $this->reference,
            'item_name' => $this->item_name,
            'status' => $this->status,
            'scheduled_for' => $this->scheduled_for,
            // The hotel-local schedule the availability rules use.
            'scheduled_date' => $this->scheduled_date?->toDateString(),
            'scheduled_time' => $this->scheduled_time !== null ? substr($this->scheduled_time, 0, 5) : null,
            'last_date' => $this->last_date?->toDateString(),
            'pax' => $this->pax,
            'notes' => $this->notes,
            // Present when loaded with withExists()/loadExists(), so nesting a
            // booking in another resource never costs a query per row.
            'cancellation_requested' => $this->when(
                array_key_exists('cancellation_requested', $this->resource->getAttributes()),
                fn () => (bool) $this->cancellation_requested,
            ),
            // A guest's own booking that staff have yet to answer (spec 048).
            'awaiting_approval' => $this->resource->isAwaitingApproval(),
            'approval_requested_at' => $this->approval_requested_at,
            'charge_model' => $this->charge_model,
            'expected_value' => $this->expected_value,
            // How the value came about (spec 046): the price and basis the
            // booking was made with, unless a person entered the amount.
            'unit_price' => $this->unit_price,
            'price_basis' => $this->price_basis,
            'value_entered' => (bool) $this->value_entered,
            'currency' => $this->currency,
            'paid' => $this->when($showsPayment, fn () => $this->resource->isPaid()),
            'can_be_paid' => $this->when($showsPayment, fn () => $this->resource->canBePaid()),
            'sale_id' => $this->when(
                $showsPayment && $request->user()?->hasPermission(Permission::SALES_VIEW),
                fn () => $this->activeSale?->id,
            ),
            'origin' => $this->origin,
            'channel' => $this->channel,
            'created_by_user_id' => $this->created_by_user_id,
            'confirmed_at' => $this->confirmed_at,
            'realised_at' => $this->realised_at,
            'cancelled_at' => $this->cancelled_at,
            'cancellation_reason' => $this->cancellation_reason,
            // Set when its reservation ended and took the booking with it.
            'cancellation_cause' => $this->cancellation_cause,
            // What the guest was last told about it (spec 048); null when nothing was due.
            'guest_update' => BookingUpdateResource::make($this->whenLoaded('guestUpdate')),
            'evidence_level' => $this->evidence_level,
            'context' => $this->context,
            'guest' => GuestResource::make($this->whenLoaded('guest')),
            'stay' => StayResource::make($this->whenLoaded('stay')),
            'activity' => ActivityResource::make($this->whenLoaded('activity')),
            'recommendation' => RecommendationResource::make($this->whenLoaded('recommendation')),
            'created_by' => UserResource::make($this->whenLoaded('createdBy')),
            'outcome' => RecommendationOutcomeResource::make($this->whenLoaded('outcomeLink')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
