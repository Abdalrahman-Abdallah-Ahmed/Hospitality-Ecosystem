<?php

namespace App\Observers;

use App\Enums\ActorKind;
use App\Enums\OutcomeType;
use App\Models\Recommendation;
use App\Models\RecommendationOutcome;
use App\Support\Ai\AiActivityRecorder;
use App\Support\Audit\EventLogger;

/**
 * How a guest answered a pitch becomes a guest_outreach entry (SPEC-083 R5).
 * Only outcomes of recommendations the Concierge actually pitched count;
 * an outcome recorded at the desk for an unpitched one is not AI outreach.
 */
class RecommendationOutcomeObserver
{
    private const ACTIONS = [
        OutcomeType::ACCEPTED->value => 'pitch.accepted',
        OutcomeType::BOOKED->value => 'pitch.accepted',
        OutcomeType::DECLINED->value => 'pitch.declined',
        OutcomeType::EXPIRED->value => 'pitch.no_answer',
    ];

    public function created(RecommendationOutcome $outcome): void
    {
        $this->record($outcome, created: true);
    }

    /**
     * Only a change of outcome counts: saving the same value again (or
     * changing something else) must not add a second entry.
     */
    public function updated(RecommendationOutcome $outcome): void
    {
        if ($outcome->wasChanged('outcome')) {
            $this->record($outcome, created: false);
        }
    }

    /**
     * The outreach entry this change becomes, or null when it is not outreach.
     * The outcome's own audit entry is skipped exactly when this is not null,
     * so a guest's answer is listed once (spec 050).
     *
     * @return array{action: string, recommendation: Recommendation}|null
     */
    public static function outreachFor(RecommendationOutcome $outcome, bool $created): ?array
    {
        // A staff member recording the answer is their action, listed under
        // their name, not outreach by the AI.
        if (EventLogger::currentActorKind() === ActorKind::USER) {
            return null;
        }

        $action = self::ACTIONS[$outcome->outcome?->value] ?? null;

        if ($action === null || (! $created && ! $outcome->wasChanged('outcome'))) {
            return null;
        }

        // `pitch.accepted` once, whether the guest said yes and then booked
        // or booked straight away.
        if (! $created && $outcome->outcome === OutcomeType::BOOKED && $outcome->getOriginal('outcome') === OutcomeType::ACCEPTED) {
            return null;
        }

        $recommendation = Recommendation::withoutGlobalScope('hotel')->with('reservation.guest')->find($outcome->recommendation_id);

        return $recommendation?->pitch_decision_id === null ? null : ['action' => $action, 'recommendation' => $recommendation];
    }

    private function record(RecommendationOutcome $outcome, bool $created): void
    {
        $outreach = self::outreachFor($outcome, $created);

        if ($outreach === null) {
            return;
        }

        AiActivityRecorder::outreach(
            action: $outreach['action'],
            target: $outreach['recommendation'],
            actedFor: $outreach['recommendation']->reservation?->guest,
            tool: 'UpdateRecommendationTool',
            changes: $outcome->loggedChangeSet(withFrom: ! $created),
        );
    }
}
