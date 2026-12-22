<?php

namespace App\Http\Resources;

use App\Enums\BookingUpdateStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a booking's guest was last told (spec 048), as `guest_update` on the
 * booking.
 */
class BookingUpdateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'kind' => $this->kind,
            // Staff need not tell a waiting message from one being sent.
            'status' => $this->status === BookingUpdateStatus::PENDING ? BookingUpdateStatus::SENDING : $this->status,
            'channels' => ['whatsapp' => $this->whatsapp, 'email' => $this->email],
            'reason' => $this->reason(),
            'at' => $this->settled_at ?? $this->created_at,
        ];
    }
}
