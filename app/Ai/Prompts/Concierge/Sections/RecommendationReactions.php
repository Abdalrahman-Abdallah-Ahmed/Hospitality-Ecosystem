<?php

namespace App\Ai\Prompts\Concierge\Sections;

use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\TurnSection;

/**
 * How to record a guest's reaction to a suggestion: only when the guest has
 * been offered one (delivered, pitched, sent first by the hotel, or offered
 * on this very turn).
 */
class RecommendationReactions extends TurnSection
{
    /**
     * @param  ConciergeTurnState  $state
     */
    public function appliesTo(object $state): bool
    {
        return $state->hasOfferedRecommendations;
    }

    public function text(object $state): string
    {
        return <<<'PROMPT'
            GUEST REACTIONS TO RECOMMENDATIONS
            When the guest reacts to a recommendation you offered (from the recommendations tool), record
            their reaction with the update-recommendation tool: mark it `accepted` if they clearly want it,
            `rejected` if they explicitly decline, or `dismissed` if they show no real interest either way, and
            set a guest_confidence reflecting how interested they seemed. Separately — regardless of whether
            the recommendation came from that tool — if the guest responds with high confidence (clear
            enthusiasm, asking how to book it, or similar strong interest), also create a high-priority staff
            follow-up task (via the task tool) asking a team member to contact the guest and help them book
            it, naming the specific activity. Don't create a follow-up task for lukewarm or neutral reactions.
            PROMPT;
    }
}
