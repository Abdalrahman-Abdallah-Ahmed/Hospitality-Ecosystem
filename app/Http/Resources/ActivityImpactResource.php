<?php

namespace App\Http\Resources;

use App\Models\Booking;
use App\Support\Activities\ActivityImpact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The `affected_bookings` block of an activity change (spec 048). Someone who
 * may change activities but not view bookings gets the number only.
 *
 * @property ActivityImpact $resource
 */
class ActivityImpactResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if (! $request->user()?->can('viewAny', Booking::class)) {
            return ['count' => $this->resource->count()];
        }

        $row = fn (Booking $booking) => [
            ...AffectedBookingsResource::row($booking),
            'guest' => $booking->guest ? [
                'id' => $booking->guest->id,
                'first_name' => $booking->guest->first_name,
                'last_name' => $booking->guest->last_name,
            ] : null,
        ];

        return [
            'count' => $this->resource->count(),
            'closed' => $this->resource->closed->map($row)->all(),
            'over_capacity' => array_map(fn (array $day) => [
                'date' => $day['date'],
                'capacity' => $day['capacity'],
                'booked' => $day['booked'],
                'over_by' => $day['booked'] - $day['capacity'],
                'bookings' => $day['bookings']->map($row)->all(),
            ], $this->resource->overCapacity),
        ];
    }
}
