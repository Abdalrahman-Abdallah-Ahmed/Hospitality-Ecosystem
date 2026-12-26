<?php

namespace App\Http\Resources;

use App\Enums\ReservationRoomStatus;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sale, with only a name for each record it points to: seeing sales does not
 * open the guest, booking or user behind them (spec 049).
 */
class SaleResource extends JsonResource
{
    /** What toArray() reads; load these with the sale. */
    public const RELATIONS = ['guest', 'room', 'booking', 'reservation.reservationRooms.room', 'createdBy', 'voidedBy'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'item' => $this->item,
            'category' => $this->category,
            'amount' => $this->amount,
            'currency' => $this->currency,
            // What a room payment covers, in the reservation's currency (spec 052).
            'covered_amount' => $this->covered_amount,
            'covered_currency' => $this->covered_currency,
            'sold_at' => $this->sold_at,
            'guest' => $this->guest ? [
                'id' => $this->guest->id,
                'name' => trim("{$this->guest->first_name} {$this->guest->last_name}") ?: null,
            ] : null,
            'room' => $this->room ? ['id' => $this->room->id, 'room_number' => $this->room->room_number] : null,
            'booking' => $this->booking ? ['id' => $this->booking->id, 'reference' => $this->booking->reference] : null,
            'reservation' => $this->reservation ? [
                'id' => $this->reservation->id,
                'code' => $this->reservation->reservation_id,
                'rooms' => $this->currentRooms($this->reservation),
            ] : null,
            'stay_id' => $this->stay_id,
            'receipt_number' => $this->receipt_number,
            'source' => $this->source,
            'created_by' => $this->createdBy ? ['id' => $this->createdBy->id, 'name' => $this->createdBy->name] : null,
            'created_at' => $this->created_at,
            'voided' => $this->voided_at !== null,
            'voided_at' => $this->voided_at,
            'voided_by' => $this->voidedBy ? ['id' => $this->voidedBy->id, 'name' => $this->voidedBy->name] : null,
            'void_reason' => $this->void_reason,
        ];
    }

    /**
     * The rooms the reservation has now, in line order. Not stored on the sale:
     * `room` stays the room at the time of sale.
     *
     * @return list<array{id: string, room_number: string}>
     */
    private function currentRooms(Reservation $reservation): array
    {
        return $reservation->reservationRooms
            ->reject(fn (ReservationRoom $line) => $line->status === ReservationRoomStatus::CANCELLED)
            ->pluck('room')
            ->filter()
            ->unique('id')
            ->map(fn (Room $room) => ['id' => $room->id, 'room_number' => $room->room_number])
            ->values()
            ->all();
    }
}
