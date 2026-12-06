<?php

namespace App\Http\Resources\Core;

use App\Enums\NotificationKind;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One notice kind as the signed-in user receives it (spec 037, FR-013): its
 * channels, whether it emails them now, its default, and whether that email
 * is mandatory. `email` is null for a kind that is never emailed.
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

        return [
            'kind' => $kind->value,
            'channels' => $kind->channels(),
            'email' => $kind->hasMail() ? $this->user->wantsEmail($kind) : null,
            'email_default' => $kind->emailByDefault(),
            'mandatory' => $kind->mandatory(),
        ];
    }
}
