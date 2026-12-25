<?php

namespace App\Http\Resources;

use App\Enums\ReservationPaymentStatus;
use App\Enums\ReservationRoomStatus;
use App\Support\Sales\ReservationBalance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReservationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'hotel_id' => $this->hotel_id,
            'guest_id' => $this->guest_id,
            // The property management system's own reference, not this row's id.
            'reservation_id' => $this->reservation_id,
            'arrival_date' => $this->arrival_date,
            'departure_date' => $this->departure_date,
            'status' => $this->status,
            'adults' => $this->adults,
            'children' => $this->children,
            'children_ages' => $this->children_ages,
            'source' => $this->source,
            'special_requests' => $this->special_requests,
            'reservation_value' => $this->reservation_value,
            'currency' => $this->currency,
            // Only where the paid amount was loaded: never on a nested reservation (spec 051).
            'payment' => $this->whenHas('paid_amount', fn () => $this->payment()),
            'payments' => SaleResource::collection($this->whenLoaded('payments')),
            'hotel' => HotelResource::make($this->whenLoaded('hotel')),
            'guest' => GuestResource::make($this->whenLoaded('guest')),
            'guest_count' => $this->whenLoaded('reservationGuests', fn () => $this->reservationGuests
                ->filter(fn ($member) => $member->guest !== null)
                ->count()),
            'guests' => $this->whenLoaded('reservationGuests', fn () => $this->reservationGuests
                ->filter(fn ($member) => $member->guest !== null)
                ->map(fn ($member) => [
                    ...GuestResource::make($member->guest)->resolve(),
                    'is_primary' => $member->is_primary,
                ])
                ->values()),
            // Every line, cancelled ones included, for history.
            'rooms' => ReservationRoomResource::collection($this->whenLoaded('reservationRooms')),
            'room_summary' => $this->whenLoaded('reservationRooms', fn () => $this->roomSummary()),
            'stay' => StayResource::make($this->whenLoaded('stay')),
            'recommendations' => RecommendationResource::collection($this->whenLoaded('recommendations')),
            // Only in the answer to a change that concerns them (spec 046).
            'activity_bookings' => $this->when($this->resource->activityBookings !== null, fn () => AffectedBookingsResource::make($this->resource->activityBookings)),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * @return array{status: ReservationPaymentStatus, paid: string, left: ?string, can_be_paid: bool}
     */
    private function payment(): array
    {
        $balance = ReservationBalance::for($this->resource);

        return [
            'status' => $balance->status,
            'paid' => $balance->paid,
            'left' => $balance->left,
            'can_be_paid' => $balance->canBePaid,
        ];
    }

    /**
     * Live lines counted per room type: "2 × Deluxe, 1 × Suite".
     *
     * @return array<int, array{room_type_id: string, room_type_name: ?string, quantity: int}>
     */
    private function roomSummary(): array
    {
        return $this->reservationRooms
            ->reject(fn ($line) => $line->status === ReservationRoomStatus::CANCELLED)
            ->groupBy('room_type_id')
            ->map(fn ($lines, $typeId) => [
                'room_type_id' => $typeId,
                'room_type_name' => $lines->first()->roomType?->name,
                'quantity' => $lines->count(),
            ])
            ->values()
            ->all();
    }
}
