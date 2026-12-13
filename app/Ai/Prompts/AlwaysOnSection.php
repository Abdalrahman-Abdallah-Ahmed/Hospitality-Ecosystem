<?php

namespace App\Ai\Prompts;

/**
 * A section every turn gets, with the same words every time (spec 041,
 * FR-002, FR-003). Its text cannot read the turn state, so it cannot vary:
 * the always-on sections come first and form the prefix the provider can
 * cache. Names, dates and anything else per turn belong in a context
 * section, listed last.
 */
abstract class AlwaysOnSection extends TurnSection
{
    final public function appliesTo(object $state): bool
    {
        return true;
    }

    final public function text(object $state): string
    {
        return $this->fixedText();
    }

    abstract protected function fixedText(): string;
}
