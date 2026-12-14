<?php

namespace App\Ai\Guardrails;

use App\Ai\Prompts\Advisor\AdvisorPrompt;
use App\Ai\Prompts\Concierge\ConciergePrompt;

/**
 * Which guard checks one agent runs (spec 042, FR-002). Set in code only:
 * no setting reads it and a hotel cannot change it (FR-003). Every profile
 * screens the user's message; the output checks differ.
 */
final readonly class GuardProfile
{
    /**
     * @param  list<GuardCheck>  $outputChecks  the checks a reply must pass, in order
     * @param  'guest'|'admin'  $speaker  who writes to the agent
     * @param  class-string<ConciergePrompt|AdvisorPrompt>  $prompt  the agent's instruction section list
     * @param  string  $fallbackReply  the safe reply sent when the conversation is not handed to staff
     */
    public function __construct(
        public array $outputChecks,
        public string $speaker,
        public string $prompt,
        public string $fallbackReply,
    ) {}

    /**
     * The Guest Concierge: a guest on WhatsApp, strict.
     */
    public static function concierge(): self
    {
        return new self(
            outputChecks: [
                GuardCheck::INSTRUCTION_LEAK,
                GuardCheck::INTERNAL_LABELS,
                GuardCheck::CLAIMED_ACTION,
                GuardCheck::UNSUPPORTED_FACT,
                GuardCheck::REPLY_LANGUAGE,
            ],
            speaker: 'guest',
            prompt: ConciergePrompt::class,
            fallbackReply: 'guardrails.safe_reply.rephrase',
        );
    }

    /**
     * The Admin Advisor: staff, lighter. Admins read raw figures from many
     * tools, so prices and times are not checked (research R8).
     */
    public static function advisor(): self
    {
        return new self(
            outputChecks: [
                GuardCheck::INSTRUCTION_LEAK,
                GuardCheck::INTERNAL_LABELS,
                GuardCheck::CLAIMED_ACTION,
                GuardCheck::REPLY_LANGUAGE,
            ],
            speaker: 'admin',
            prompt: AdvisorPrompt::class,
            fallbackReply: 'guardrails.safe_reply.advisor',
        );
    }

    /**
     * The tag that frames the user's words (research R4): `guest_message`,
     * `admin_message`. The MessageScreening sections name the same tags.
     */
    public function messageTag(): string
    {
        return "{$this->speaker}_message";
    }
}
