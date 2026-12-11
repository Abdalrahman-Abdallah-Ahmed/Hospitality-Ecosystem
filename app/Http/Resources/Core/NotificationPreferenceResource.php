<?php

namespace App\Http\Resources\Core;

use App\Enums\NotificationKind;
use App\Models\User;
use App\Support\Settings\HotelSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One notice kind as the signed-in user receives it (spec 037, FR-013): its
 * channels, whether it emails them now, its default, and whether that email
 * is mandatory. `email` is null for a kind that is never emailed. Both are
 * read against the hotel the request works in, whose email default delivery
 * applies to a user who has not chosen.
 *
 * @property NotificationKind $resource
 */
class NotificationPreferenceResource extends JsonResource
{
    public function __construct(NotificationKind $kind, private readonly User $user)
    {
        parent::__construct($kind);
    }

    public function toArray(Request $request): array
    {
        $kind = $this->resource;
        $hotel = resolveHotel($this->user);

        return [
            'kind' => $kind->value,
            'channels' => $kind->channels(),
            'email' => $kind->hasMail() ? $this->user->wantsEmail($kind, $hotel) : null,
            'email_default' => $hotel && $kind->hasMail() ? (bool) HotelSettings::for($hotel)->emailDefault($kind) : $kind->emailByDefault(),
            'mandatory' => $kind->mandatory(),
        ];
    }
}
