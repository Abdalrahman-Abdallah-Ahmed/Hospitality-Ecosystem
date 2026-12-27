<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Support\Audit\EventLabels;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

class EventLogResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Hotel staff see who at the platform acted, but not their contact
        // details or IP. Stored rows don't change. Only hotel users read this
        // resource (spec 028).
        $trimmed = $this->actorIsPlatformOrGone();

        return [
            'id' => $this->id,
            'hotel_id' => $this->hotel_id,
            'event_type' => $this->event_type,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'actor_type' => $this->actor_type,
            'actor_id' => $this->actor_id,
            'actor_kind' => $this->actor_kind,
            'changes' => $this->changes,
            // `hidden_fields` is for the unified log (spec 050), not part of this shape.
            'context' => $this->context === null ? null : (Arr::except($this->context, $trimmed ? ['ip', 'hidden_fields'] : ['hidden_fields']) ?: null),
            'evidence_level' => $this->evidence_level,
            'reason' => $this->reason,
            'labels' => EventLabels::for($this->resource, $this->changes, $this->context['changed_fields'] ?? []),
            'occurred_at' => $this->occurred_at,
            // The actor morphs; only a User has a resource of its own, so
            // anything else is handed back as the model serialises itself.
            'actor' => $this->whenLoaded('actor', function () use ($trimmed) {
                if ($trimmed) {
                    return $this->actor?->only(['id', 'name']);
                }

                return $this->actor instanceof User ? UserResource::make($this->actor) : $this->actor;
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
