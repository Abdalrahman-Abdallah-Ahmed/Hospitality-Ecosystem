<?php

namespace App\Http\Resources;

use App\Services\Ai\AdvisorTurn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Ai\Models\ConversationMessage;

/**
 * One message of an advisor chat as the admin read it (spec 043). Four fields
 * by name: tool calls, tool results, usage and the rest of the stored row are
 * never read into the response.
 *
 * @mixin ConversationMessage
 */
class AdvisorMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sender' => $this->role === 'user' ? 'admin' : 'advisor',
            // A turn put to the admin for confirmation has no text of its own:
            // what they were shown is kept beside it.
            'text' => AdvisorTurn::savedQuestion($this->meta)['text'] ?? $this->content,
            'sent_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
