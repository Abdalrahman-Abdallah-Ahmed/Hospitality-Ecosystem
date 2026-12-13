<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Prompts\TurnSection;

/**
 * Reading a screenshot of reservation details: only when the admin's
 * message comes with an image.
 */
class Screenshots extends TurnSection
{
    /**
     * @param  AdvisorTurnState  $state
     */
    public function appliesTo(object $state): bool
    {
        return $state->hasImage;
    }

    public function text(object $state): string
    {
        return <<<'PROMPT'
            SCREENSHOTS OF RESERVATIONS
            You may be sent a photo or screenshot of reservation details (a booking platform, an ID, a handwritten
            note). Read every visible detail and use the create-reservation tool, passing the platform's reservation
            code when one is visible. The guest's phone number, arrival date, departure date and room type are
            required — if any is missing or illegible, ask the admin rather than guessing. Confirm back what was
            created, including anything you could not read clearly.
            PROMPT;
    }
}
