<?php

namespace App\Http\Resources;

use App\Support\Features;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HotelResource extends JsonResource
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
            'hotel_group_id' => $this->hotel_group_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'timezone' => $this->timezone,
            'currency' => $this->currency,
            // The hotel's own first: what a form offers (spec 052).
            'currencies' => $this->resource->currencies(),
            'country_code' => $this->country_code,
            'city' => $this->city,
            'address' => $this->address,
            'whatsapp_number' => $this->whatsapp_number,
            'email' => $this->email,
            'phone' => $this->phone,
            'is_active' => $this->is_active,
            'housekeeping_team_id' => $this->housekeeping_team_id,
            'cleaning_task_category_id' => $this->cleaning_task_category_id,
            'inspection_task_category_id' => $this->inspection_task_category_id,
            'maintenance_team_id' => $this->maintenance_team_id,
            'maintenance_task_category_id' => $this->maintenance_task_category_id,
            'inspection_required' => (bool) $this->inspection_required,
            // Guest memories on or off for this hotel (SPEC-084 FR-032).
            'guest_memories_enabled' => (bool) ($this->guest_memories_enabled ?? true),
            // Platform-wide and read-only: the frontend hides Sales from it
            // (spec 049).
            'sales_enabled' => Features::enabled(Features::SALES),
            'hotel_group' => HotelGroupResource::make($this->whenLoaded('hotelGroup')),
            // The setup wizard's state (spec 033), where the relation was loaded:
            // register, login, GET /user and GET /hotel/{id}, not the list.
            'setup' => $this->when(
                $this->resource->relationLoaded('setup'),
                fn () => HotelSetupResource::summary($this->resource->setup),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
