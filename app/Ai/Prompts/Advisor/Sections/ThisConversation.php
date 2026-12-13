<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Prompts\TurnSection;

/**
 * Who the admin is, which hotel, the hotel's date and the reply language.
 */
class ThisConversation extends TurnSection
{
    /**
     * @param  AdvisorTurnState  $state
     */
    public function text(object $state): string
    {
        $language = $state->locale === 'ar' ? 'Arabic' : 'English';

        return "THIS CONVERSATION\n"
            ."You are talking to {$state->adminName}, an admin of hotel {$state->hotelName}.\n"
            ."Today at the hotel is {$state->today}. Dates the admin gives (\"tomorrow\", \"next Friday\") are hotel dates.\n"
            ."Reply in the language the admin writes in (this message: {$language}).";
    }
}
