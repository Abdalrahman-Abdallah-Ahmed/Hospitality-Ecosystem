<?php

namespace App\Ai\Prompts;

/**
 * One named piece of an agent's instructions (spec 041, FR-001, FR-018):
 * its text and the rule that says when a turn gets it.
 *
 * Both methods are pure: they read only the turn state they are given,
 * never the clock or the database, so the same turn state always gives the
 * same instructions (FR-005). Whatever a section needs is read once into
 * the turn state before the prompt is assembled.
 */
interface Section
{
    /**
     * The section's name, unique within its agent, used by tests and errors.
     */
    public function name(): string;

    /**
     * Whether this turn gets the section.
     */
    public function appliesTo(object $state): bool;

    /**
     * The section's text for this turn.
     */
    public function text(object $state): string;
}
