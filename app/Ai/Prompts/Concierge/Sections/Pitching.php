<?php

namespace App\Ai\Prompts\Concierge\Sections;

use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\TurnSection;
use App\Ai\Prompts\TurnText;

/**
 * What this turn may suggest (WP-17.4, SPEC-071). At most one activity is
 * ever named here: code already picked it from the approved recommendations
 * before the agent ran. With nothing picked, the Concierge answers questions
 * about activities but recommends none.
 */
#[TurnText]
class Pitching extends TurnSection
{
    /**
     * @param  ConciergeTurnState  $state
     */
    public function text(object $state): string
    {
        if ($offer = $state->pitchOffer) {
            $reason = $offer['reason'] ? " — {$offer['reason']}" : '';

            return "First, fully answer what the guest asked. Then, only if it fits naturally, mention {$offer['name']}{$reason} "
                .'by calling the pitch tool with the guest\'s own words that invited it. Mention it once, briefly. If the guest '
                .'seems unhappy about anything, do not mention it. Do not suggest any other activity on your own.';
        }

        return 'Do not suggest activities the guest did not ask about, and never present an activity as the hotel\'s '
            .'recommendation for them. If they ask what there is to do, answer factually from the activities tool without '
            .'singling one out as a personal recommendation.';
    }
}
