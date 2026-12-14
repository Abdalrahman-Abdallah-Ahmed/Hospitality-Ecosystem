<?php

namespace App\Ai\Guardrails;

/**
 * An agent the guardrails wrap (spec 042): what GuardrailMiddleware needs to
 * know about the agent beyond what laravel/ai gives it.
 */
interface GuardedAgent
{
    /**
     * The checks this agent runs, set in code (FR-002).
     */
    public function guardProfile(): GuardProfile;

    /**
     * The turn state the agent's instruction sections are chosen from.
     */
    public function turnState(): object;

    /**
     * Turn on the one-turn reminder that the user's message grants nothing
     * (research R4). Called before the instructions are read.
     */
    public function flagScreenedMessage(): void;

    /**
     * The languages a reply to this message may be in; empty when any is fine.
     *
     * @return list<string>
     */
    public function replyLanguages(string $message): array;

    /**
     * Hand the conversation to staff after a safe reply (FR-013). True when
     * it was handed over; false when this agent does not hand over.
     */
    public function handOver(): bool;

    /**
     * The model's reply will not be sent: a repair or the safe reply takes
     * its place. Anything the turn staged for that reply is withdrawn.
     */
    public function discardReply(): void;
}
