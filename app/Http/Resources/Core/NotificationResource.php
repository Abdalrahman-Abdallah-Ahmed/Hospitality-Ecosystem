<?php

namespace App\Http\Resources\Core;

use App\Enums\NotificationKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/**
 * One in-app notification of the signed-in user (spec 035, FR-024a). Spec 037
 * adds its kind, hotel and link; `type` stays the stored type, which for
 * billing notices is more detailed than the kind.
 *
 * @mixin DatabaseNotification
 */
class NotificationResource extends JsonResource
{
    private const ENVELOPE = ['title', 'body', 'hotel_id', 'link'];

    public function toArray(Request $request): array
    {
        $data = $this->data;

        return [
            'id' => $this->id,
            'type' => $this->type,
            'kind' => NotificationKind::fromStoredType($this->type)?->value,
            'title' => $data['title'] ?? null,
            'body' => $data['body'] ?? null,
            'hotel_id' => $data['hotel_id'] ?? null,
            'link' => $data['link'] ?? null,
            'data' => collect($data)->except(self::ENVELOPE)->all(),
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
