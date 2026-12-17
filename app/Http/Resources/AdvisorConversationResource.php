<?php

namespace App\Http\Resources;

use App\Models\AdvisorConversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One entry of the advisor chat history (spec 043): what the dashboard needs to
 * list it and send its id back to the chat. Nothing about the participant,
 * hotel, channel or deletion is exposed.
 *
 * @mixin AdvisorConversation
 */
class AdvisorConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'created_at' => $this->created_at?->toIso8601String(),
            'last_active_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
