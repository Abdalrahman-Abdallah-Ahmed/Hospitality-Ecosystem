<?php

namespace App\Http\Resources;

use App\Models\Booking;
use App\Support\Bookings\AffectedBookings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * The `activity_bookings` block of a reservation change (spec 046). Read by
 * staff who may not hold bookings.view, so it carries only what is needed to
 * recognise a booking: no guest details and no value.
 *
 * @property AffectedBookings $resource
 */
class AffectedBookingsResource extends JsonResource
{
    /**
     * @return array{cancelled: list<array<string, mixed>>, kept_prepaid: list<array<string, mixed>>, needs_attention: list<array<string, mixed>>}
     */
    public function toArray(Request $request): array
    {
        return [
            'cancelled' => $this->list($this->resource->cancelled),
            'kept_prepaid' => $this->list($this->resource->keptPrepaid),
            'needs_attention' => $this->list($this->resource->needsAttention),
        ];
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return list<array<string, mixed>>
     */
    private function list(Collection $bookings): array
    {
        return $bookings->map(self::row(...))->values()->all();
    }

    /**
     * What is needed to recognise a booking. ActivityImpactResource adds the
     * guest for people who may view bookings.
     *
     * @return array<string, mixed>
     */
    public static function row(Booking $booking): array
    {
        return [
            'id' => $booking->id,
            'reference' => $booking->reference,
            'item_name' => $booking->item_name,
            'scheduled_date' => $booking->scheduled_date?->toDateString(),
            'scheduled_time' => $booking->scheduled_time !== null ? substr($booking->scheduled_time, 0, 5) : null,
            'pax' => $booking->pax,
            'status' => $booking->status->value,
            'charge_model' => $booking->charge_model->value,
        ];
    }
}
