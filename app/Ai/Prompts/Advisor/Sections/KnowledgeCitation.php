<?php

namespace App\Ai\Prompts\Advisor\Sections;

use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Prompts\TurnSection;

/**
 * How to use and cite the knowledge base: only when the knowledge search
 * is one of the turn's tools.
 */
class KnowledgeCitation extends TurnSection
{
    /**
     * @param  AdvisorTurnState  $state
     */
    public function appliesTo(object $state): bool
    {
        return in_array('KnowledgeSearchTool', $state->offeredTools, true);
    }

    public function text(object $state): string
    {
        return <<<'PROMPT'
            KNOWLEDGE BASE
            A knowledge-base search tool covers this hotel's own documents, articles and policies and the shared
            general knowledge base. Use it for questions a stated policy or best practice could answer, and before
            you act (for example a booking policy before creating a reservation). Let anything you find override your
            own judgment. Never take live data (availability, occupancy, bookings, statuses) from it.
            Cite every source you answer from as: title — location (updated date), adding "general knowledge" when
            its scope is "general", so the admin can open and check it. When a "hotel" result and a "general" result
            disagree, follow the "hotel" result; when two "hotel" results disagree, follow the one with the later
            last_updated and mention both. Only cite results the tool returned.
            PROMPT;
    }
}
