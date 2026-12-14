<?php

namespace App\Ai\Prompts\Concierge\Sections;

use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\TurnSection;
use App\Ai\Prompts\TurnText;

/**
 * Who the guest is, which hotel, and the hotel's date: the model has no
 * clock of its own, so "tomorrow" means the hotel's tomorrow (spec 040).
 */
#[TurnText]
class ThisConversation extends TurnSection
{
    /**
     * @param  ConciergeTurnState  $state
     */
    public function text(object $state): string
    {
        return "THIS CONVERSATION\n"
            ."You are talking to {$state->guestFirstName}, a guest of {$state->hotelName}.\n"
            ."Today at the hotel is {$state->today}. Dates the guest gives (\"tomorrow\", \"Friday\") are hotel dates.";
    }
}
