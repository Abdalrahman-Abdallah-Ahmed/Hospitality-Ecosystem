<?php

namespace App\Support\Audit;

use App\Models\AiInsights;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Recommendation;
use App\Models\RecommendationOutcome;
use App\Models\Task;

/**
 * What the unified log leaves out of an entry's changes (spec 050, FR-019):
 * text the AI wrote or a guest said. Applied when reading, so stored rows and
 * the history of one record stay as they are.
 */
class HiddenText
{
    /** Named events that store a guest's words directly. */
    private const BY_EVENT = [
        'booking.cancellation_requested' => ['reason'],
        'booking.cancellation_declined' => ['note'],
        'task.escalation_repeated' => ['reason'],
        'task.request_detail_added' => ['detail'],
        'task.room_change_requested' => ['reason', 'preference'],
        // Outreach entries carry the outcome's changes onto the recommendation.
        'pitch.accepted' => ['decline_reason'],
        'pitch.declined' => ['decline_reason'],
        'pitch.no_answer' => ['decline_reason'],
    ];

    /**
     * @return array{changes: array<string, mixed>|null, hidden: list<string>}
     */
    public static function redact(EventLog $entry): array
    {
        $changes = $entry->changes ?? [];
        $hidden = array_values(array_intersect(self::fieldsFor($entry), array_keys($changes)));
        $kept = array_diff_key($changes, array_flip($hidden));

        return ['changes' => $kept === [] ? null : $kept, 'hidden' => $hidden];
    }

    /**
     * What the row itself names, so a model only has to declare its hidden
     * fields, plus what rows written before that name did not.
     *
     * @return list<string>
     */
    private static function fieldsFor(EventLog $entry): array
    {
        $olderRows = match ($entry->subject_type) {
            (new AiInsights)->getMorphClass() => (new AiInsights)->eventHiddenFields(),
            (new Recommendation)->getMorphClass() => (new Recommendation)->eventHiddenFields(),
            (new Booking)->getMorphClass() => (new Booking)->eventHiddenFields(),
            (new RecommendationOutcome)->getMorphClass() => (new RecommendationOutcome)->eventHiddenFields(),
            // An older task entry has no stored name, and nothing tells who
            // wrote it, so its text stays hidden.
            (new Task)->getMorphClass() => $entry->subject_name === null ? Task::HIDDEN_FIELDS : [],
            default => [],
        };

        return array_values(array_unique([
            ...($entry->context['hidden_fields'] ?? []),
            ...$olderRows,
            ...(self::BY_EVENT[$entry->event_type] ?? []),
        ]));
    }
}
