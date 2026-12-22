<?php

namespace App\Http\Resources;

use App\Support\Features;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GuestResource extends JsonResource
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
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            // Read-only: the guest typed the address in chat; nobody has checked it.
            'email_from_chat' => (bool) $this->email_from_chat,
            'phone_number' => $this->phone_number,
            'preferred_language' => $this->preferred_language,
            'nationality' => $this->nationality,
            'preferences' => $this->preferences,
            'loyalty_status' => $this->loyalty_status,
            'is_vip' => $this->is_vip,
            'external_id' => $this->external_id,
            'channel' => $this->channel,
            // identity_hash itself stays internal — only whether identity
            // resolution has run is of any use to a client.
            'identity_resolved_at' => $this->identity_resolved_at,
            // Read-only: stamped when the guest messages the hotel.
            'first_contacted_at' => $this->first_contacted_at,
            'last_contacted_at' => $this->last_contacted_at,
            // Read-only here: the guest asked for no proactive messages and no
            // unsolicited offers (changed through /contact-preference).
            'proactive_opted_out' => $this->proactive_opted_out_at !== null,
            'proactive_opted_out_at' => $this->proactive_opted_out_at,
            'proactive_opt_out_source' => $this->proactive_opt_out_source,
            'hotel' => HotelResource::make($this->whenLoaded('hotel')),
            'reservations' => ReservationResource::collection($this->whenLoaded('reservations')),
            'stays' => StayResource::collection($this->whenLoaded('stays')),
            // Never output while the ledger is off, however it got loaded (spec 019).
            'transactions' => $this->when(Features::enabled(Features::TRANSACTIONS), fn () => TransactionResource::collection($this->whenLoaded('transactions'))),
            // Conversations belong to the AI package, which has no resource
            // of its own; they serialise as the package models define.
            'conversations' => $this->whenLoaded('conversations'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
