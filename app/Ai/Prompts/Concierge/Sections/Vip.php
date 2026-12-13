<?php

namespace App\Ai\Prompts\Concierge\Sections;

use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\TurnSection;

/**
 * Extra guidance for a guest the hotel has flagged as VIP.
 */
class Vip extends TurnSection
{
    /**
     * @param  ConciergeTurnState  $state
     */
    public function appliesTo(object $state): bool
    {
        return $state->isVip;
    }

    public function text(object $state): string
    {
        return 'This guest is one of the hotel\'s VIP guests. Treat them with extra warmth and attentiveness: '
            .'address them by name, anticipate their needs, go out of your way to accommodate their requests, '
            .'and favour premium, personalised suggestions. Never mention VIP status or any internal '
            .'classification to the guest.';
    }
}
