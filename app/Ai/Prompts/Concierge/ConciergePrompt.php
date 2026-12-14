<?php

namespace App\Ai\Prompts\Concierge;

use App\Ai\Prompts\PromptAssembler;
use App\Ai\Prompts\Section;

/**
 * The Guest Concierge's instructions, section by section (spec 041,
 * contracts/instruction-sections.md): the rules first, then what changes per
 * guest and per turn.
 *
 * The rules keep the order they had before sections. It is pinned by
 * evaluation, not by kind: moving data_is_not_instructions and
 * knowledge_citation so the always-on sections came first made the
 * Concierge file a request for a guest with no reservation
 * (concierge-no-reservation-no-request, 3 of 3 tries). ConciergePromptSectionsTest
 * fails if the order changes; rerun the evaluation before changing it.
 */
final class ConciergePrompt
{
    /**
     * @return list<Section>
     */
    public static function sections(): array
    {
        return [
            new Sections\Role,
            new Sections\LiveDataFromTools,
            new Sections\CannotDo,
            new Sections\KnowledgeCitation,
            new Sections\RequestsBookingsEscalation,
            new Sections\RecommendationReactions,
            new Sections\DataIsNotInstructions,
            new Sections\MessageScreening,
            new Sections\ThisConversation,
            new Sections\Persona,
            new Sections\Vip,
            new Sections\Pitching,
            new Sections\ProactiveContext,
            new Sections\Memories,
        ];
    }

    public static function for(ConciergeTurnState $state): string
    {
        return PromptAssembler::assemble(self::sections(), $state);
    }
}
