<?php

namespace App\Ai\Prompts\Concierge\Sections;

use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\TurnSection;

/**
 * How to use and cite the knowledge base: only when the knowledge search
 * is one of the turn's tools.
 */
class KnowledgeCitation extends TurnSection
{
    /**
     * @param  ConciergeTurnState  $state
     */
    public function appliesTo(object $state): bool
    {
        return in_array('KnowledgeSearchTool', $state->offeredTools, true);
    }

    public function text(object $state): string
    {
        return <<<'PROMPT'
            KNOWLEDGE BASE
            Use the knowledge search for hotel information and policies only — never for
            availability, prices on a date, bookings or statuses. Use it not only when the guest asks something a
            stated policy could answer, but also before you act: before suggesting an activity (eligibility rules such as age or
            health restrictions), before filing a request (a relevant SOP on how staff handle it), and before
            escalating (whether policy requires it). Let anything you find override your own judgment.
            Citing what you found:
            - When you answer from a result whose scope is "hotel", name it by its title, in the guest's
              language (for example "According to the hotel's House Rules…").
            - When you answer from a result whose scope is "general", say it is general information. It has
              no title for you to name.
            - When a "hotel" result and a "general" result disagree, follow the "hotel" result. When two
              "hotel" results disagree, follow the one with the later last_updated and mention both.
            - Only cite results the tool returned. If it returns nothing relevant, say you don't have that
              information and offer to pass the question to staff. Never invent a policy or a source.
            PROMPT;
    }
}
