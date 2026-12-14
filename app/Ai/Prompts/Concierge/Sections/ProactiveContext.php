<?php

namespace App\Ai\Prompts\Concierge\Sections;

use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\TurnSection;
use App\Ai\Prompts\TurnText;

/**
 * The messages the hotel sent this guest first in the last 24 hours
 * (SPEC-073). The remembered history drops an assistant message that opens
 * it, which is exactly where a proactive message sits, so they are restated
 * here: the guest's reply is often an answer to one of them.
 */
#[TurnText]
class ProactiveContext extends TurnSection
{
    /**
     * @param  ConciergeTurnState  $state
     */
    public function appliesTo(object $state): bool
    {
        return $state->proactiveMessages !== [];
    }

    /**
     * @param  ConciergeTurnState  $state
     */
    public function text(object $state): string
    {
        return "Messages the hotel sent this guest first, in the last 24 hours:\n".implode("\n", $state->proactiveMessages)
            ."\nIf the guest replies to one of these offers, record their reaction with the update-recommendation tool using that id.";
    }
}
