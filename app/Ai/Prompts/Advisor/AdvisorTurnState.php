<?php

namespace App\Ai\Prompts\Advisor;

/**
 * What the Admin Advisor's instruction sections may read about one turn
 * (spec 041, data-model.md), read once before the prompt is assembled.
 */
final readonly class AdvisorTurnState
{
    /**
     * @param  'en'|'ar'|string  $locale  the language of the admin's message
     * @param  list<string>  $offeredTools  the names of the tools the agent is given this turn
     */
    public function __construct(
        public string $adminName,
        public string $hotelName,
        public string $today,
        public string $locale = 'en',
        public bool $hasImage = false,
        public array $offeredTools = [],
    ) {}
}
