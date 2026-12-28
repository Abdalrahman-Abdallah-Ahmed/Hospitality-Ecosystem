<?php

namespace App\Http\Resources;

use App\Models\Guest;
use App\Support\Audit\EventLabels;
use App\Support\Audit\HiddenText;
use App\Support\Audit\HistorySubjects;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * One entry of the unified activity log (spec 050). Names come from the row,
 * so no record is loaded and a deleted one still reads. Provider cost never
 * appears (spec 028).
 */
class EventLogEntryResource extends JsonResource
{
    /** Context keys that have a field of their own, or are not for the reader. */
    private const INTERNAL_CONTEXT = ['ai', 'hidden_fields', 'changed_fields', 'impersonated_user_id'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $context = $this->context ?? [];
        ['changes' => $changes, 'hidden' => $hidden] = HiddenText::redact($this->resource);
        $slug = HistorySubjects::slugFor($this->subject_type);

        return [
            'id' => $this->id,
            'occurred_at' => $this->occurred_at?->toIso8601String(),
            'event_type' => $this->event_type,
            'result' => $this->result->value,
            'reason' => $this->reason,
            'actor_kind' => $this->actor_kind->value,
            'actor' => $this->actor_id === null ? null : [
                'type' => $this->actor_type === (new Guest)->getMorphClass() ? 'guest' : 'user',
                'id' => $this->actor_id,
                'name' => $this->actor_name,
            ],
            'impersonated_user_id' => $context['impersonated_user_id'] ?? null,
            'subject' => $this->subject_id === null ? null : [
                'type' => $slug,
                'id' => $this->subject_id,
                'name' => $this->subject_name,
                'history_url' => $slug !== null && HistorySubjects::hasHistory($slug) ? "/api/history/{$slug}/{$this->subject_id}" : null,
            ],
            'changes' => $changes,
            'changed_fields' => $context['changed_fields'] ?? [],
            'hidden_fields' => $hidden,
            'labels' => EventLabels::for($this->resource, $changes, [...($context['changed_fields'] ?? []), ...$hidden]),
            'account_wide' => ($context['level'] ?? null) === 'account',
            'context' => Arr::except($context, [...self::INTERNAL_CONTEXT, ...($this->hidesActorIp() ? ['ip'] : [])]) ?: null,
            'ai' => $this->ai_category === null ? null : [
                'category' => $this->ai_category->value,
                'agent' => $this->ai_agent?->value,
                'tool' => $this->ai_tool,
                'tool_call_id' => $context['ai']['tool_call_id'] ?? null,
                'run_id' => $this->ai_run_id,
                'conversation_id' => $this->conversation_id,
                'trigger_kind' => $this->ai_trigger_kind?->value,
                'usage' => $this->ai_usage,
            ],
        ];
    }

    protected function hidesActorIp(): bool
    {
        return $this->actorIsPlatformOrGone();
    }
}
