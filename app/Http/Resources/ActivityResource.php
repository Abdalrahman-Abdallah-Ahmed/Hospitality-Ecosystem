<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ActivityResource extends JsonResource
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
            'category_id' => $this->category_id,
            'name' => $this->name,
            'description' => $this->description,
            'price' => $this->price,
            // What the price covers: per_person or per_booking.
            'price_basis' => $this->price_basis,
            'currency' => $this->currency,
            'is_active' => $this->is_active,
            'available_from' => $this->available_from?->toDateString(),
            'available_until' => $this->available_until?->toDateString(),
            'operating_hours' => $this->operating_hours,
            'unavailable_periods' => $this->unavailable_periods,
            // Pitching attributes. null = unknown, which never excludes an activity.
            'audience' => $this->audience,
            'duration_days' => $this->duration_days,
            'daily_capacity' => $this->daily_capacity,
            // Only on the change that touched them (spec 048).
            'affected_bookings' => $this->when($this->resource->impact !== null, fn () => ActivityImpactResource::make($this->resource->impact)),
            'category' => ActivityCategoryResource::make($this->whenLoaded('category')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
