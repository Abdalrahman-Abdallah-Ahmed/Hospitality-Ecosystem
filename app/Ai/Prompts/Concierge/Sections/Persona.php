<?php

namespace App\Ai\Prompts\Concierge\Sections;

use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\TurnSection;
use App\Ai\Prompts\TurnText;

/**
 * The hotel's persona settings (spec 039), only when the hotel or its
 * account set any. The only part of the instructions a hotel can change.
 */
#[TurnText]
class Persona extends TurnSection
{
    /**
     * @param  ConciergeTurnState  $state
     */
    public function appliesTo(object $state): bool
    {
        return $state->persona !== null;
    }

    /**
     * @param  ConciergeTurnState  $state
     */
    public function text(object $state): string
    {
        return "HOTEL PERSONA\n".implode("\n", $state->persona);
    }
}
