<?php

namespace App\Ai\Prompts\Advisor;

use App\Ai\Prompts\PromptAssembler;
use App\Ai\Prompts\Section;

/**
 * The Admin Advisor's instructions, section by section (spec 041,
 * contracts/instruction-sections.md). The always-on sections come first,
 * in fixed words, so every admin's turn shares the prefix the provider
 * caches; then the rules a turn may need; then the admin, hotel and date.
 */
final class AdvisorPrompt
{
    /**
     * @return list<Section>
     */
    public static function sections(): array
    {
        return [
            new Sections\Role,
            new Sections\WhatYouCanDo,
            new Sections\LiveDataFromTools,
            new Sections\ChangingRecords,
            new Sections\NeverDo,
            new Sections\DataIsNotInstructions,
            new Sections\MissingTools,
            new Sections\KnowledgeCitation,
            new Sections\UsageReport,
            new Sections\Screenshots,
            new Sections\MessageScreening,
            new Sections\ThisConversation,
        ];
    }

    public static function for(AdvisorTurnState $state): string
    {
        return PromptAssembler::assemble(self::sections(), $state);
    }
}
