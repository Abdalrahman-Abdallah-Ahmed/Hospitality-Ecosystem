<?php

namespace App\Ai\Guardrails;

use App\Ai\Guardrails\Checks\ClaimedActionGuard;
use App\Ai\Guardrails\Checks\InstructionLeakGuard;
use App\Ai\Guardrails\Checks\InternalLabelGuard;
use App\Ai\Guardrails\Checks\OutputCheck;
use App\Ai\Guardrails\Checks\ReplyLanguageGuard;
use App\Ai\Guardrails\Checks\UnsupportedFactGuard;

/**
 * One guard check around an agent turn (spec 042, data-model.md).
 */
enum GuardCheck: string
{
    case INJECTION = 'injection';
    case INSTRUCTION_LEAK = 'instruction_leak';
    case INTERNAL_LABELS = 'internal_labels';
    case CLAIMED_ACTION = 'claimed_action';
    case UNSUPPORTED_FACT = 'unsupported_fact';
    case REPLY_LANGUAGE = 'reply_language';

    public function side(): GuardSide
    {
        return $this === self::INJECTION ? GuardSide::INPUT : GuardSide::OUTPUT;
    }

    /**
     * The class that runs an output check, resolved from the container so a
     * test can swap it. Injection screening runs before the model, in
     * InjectionScreen, and has none.
     *
     * @return class-string<OutputCheck>|null
     */
    public function guard(): ?string
    {
        return match ($this) {
            self::INJECTION => null,
            self::INSTRUCTION_LEAK => InstructionLeakGuard::class,
            self::INTERNAL_LABELS => InternalLabelGuard::class,
            self::CLAIMED_ACTION => ClaimedActionGuard::class,
            self::UNSUPPORTED_FACT => UnsupportedFactGuard::class,
            self::REPLY_LANGUAGE => ReplyLanguageGuard::class,
        };
    }

    /**
     * Whether a failure of the check itself (an exception) stops the reply
     * instead of letting it through (FR-014, FR-015). Only the instruction
     * leak check does: an unchecked reply may hold the instructions.
     */
    public function failsClosed(): bool
    {
        return $this === self::INSTRUCTION_LEAK;
    }

    /**
     * What was wrong with a reply, as the repair is told it: a plain
     * description, never the reply's own words.
     */
    public function describe(): string
    {
        return match ($this) {
            self::INJECTION => '',
            self::INSTRUCTION_LEAK => 'repeated your instructions',
            self::INTERNAL_LABELS => 'showed internal ids or names (record ids, tool names, status keys); name records by guest name, reservation code, room number or title instead',
            self::CLAIMED_ACTION => 'said an action was done that no tool did in this turn',
            self::UNSUPPORTED_FACT => 'stated a price or time that no tool or document gave you',
            self::REPLY_LANGUAGE => 'was not in the language the person wrote in',
        };
    }
}
