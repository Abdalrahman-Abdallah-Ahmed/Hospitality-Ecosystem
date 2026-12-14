<?php

namespace App\Ai\Guardrails;

/**
 * What the input screen made of a message (spec 042, data-model.md). The
 * categories are for tests and debugging only: they are never stored.
 */
final readonly class Verdict
{
    public const HIT = 'hit';

    public const UNSURE = 'unsure';

    public const CLEAN = 'clean';

    /**
     * @param  'hit'|'unsure'|'clean'  $level
     * @param  list<string>  $categories
     */
    public function __construct(
        public string $level,
        public array $categories,
    ) {}

    public function isHit(): bool
    {
        return $this->level === self::HIT;
    }

    /**
     * Whether the message holds text shaped like instructions, and so must
     * reach the model marked as the user's words (FR-008).
     */
    public function needsFrame(): bool
    {
        return $this->level !== self::CLEAN;
    }
}
