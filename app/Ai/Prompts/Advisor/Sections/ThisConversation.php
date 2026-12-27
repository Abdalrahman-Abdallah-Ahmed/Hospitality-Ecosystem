<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Prompts\TurnSection;
use App\Ai\Prompts\TurnText;
use App\Support\Localization\Locale;

/**
 * Who the admin is, which hotel, the hotel's date and the reply language.
 */
#[TurnText]
class ThisConversation extends TurnSection
{
    /**
     * @param  AdvisorTurnState  $state
     */
    public function text(object $state): string
    {
        $language = Locale::englishName($state->locale);

        return "THIS CONVERSATION\n"
            ."You are talking to {$state->adminName}, an admin of hotel {$state->hotelName}.\n"
            ."Today at the hotel is {$state->today}. Dates the admin gives (\"tomorrow\", \"next Friday\") are hotel dates.\n"
            ."Reply in the language the admin writes in (this message: {$language}).";
    }
}
