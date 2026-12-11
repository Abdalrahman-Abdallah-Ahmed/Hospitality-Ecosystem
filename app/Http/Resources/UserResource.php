<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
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
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'phone_number' => $this->phone_number,
            'team_id' => $this->team_id,
            'hotel_id' => $this->hotel_id,
            'hotel_group_id' => $this->hotel_group_id,
            'group_role' => $this->group_role,
            'staff_role_id' => $this->staff_role_id,
            'email_verified_at' => $this->email_verified_at,
            // Hotel memberships. Only the super admin endpoints load them.
            'hotel_ids' => $this->whenLoaded('hotels', fn () => $this->hotels->pluck('id')->all()),
            'staff_role' => StaffRoleResource::make($this->whenLoaded('staffRole')),
            // Only once staffRole is loaded, so a listing never lazy-loads a
            // role per user just to work out permissions.
            'permissions' => $this->when(
                $this->resource->relationLoaded('staffRole'),
                fn () => array_map(fn (Permission $permission) => $permission->value, $this->permissions()),
            ),
            // The language of the user's notices (spec 039): their own choice,
            // and the one in effect. Only where permissions are, so a listing
            // never looks up a home hotel per user.
            'locale_choice' => $this->locale,
            'locale' => $this->when(
                $this->resource->relationLoaded('staffRole'),
                fn () => $this->resource->preferredLocale(),
            ),
            'team' => TeamResource::make($this->whenLoaded('team')),
            'hotel' => HotelResource::make($this->whenLoaded('hotel')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
