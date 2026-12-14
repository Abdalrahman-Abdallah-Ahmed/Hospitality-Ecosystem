<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Writes a guarded agent's reply again when the first one failed a guard
 * check (spec 042, contracts/guard-pipeline.md). One step and no tools: it
 * can only rewrite the reply from what the turn already produced, so no
 * action ever runs twice. It gets the agent's own instructions and history,
 * so the provider's cached prefix still applies. Every agent declares a time
 * limit (AgentLimitsTest); the one used is `ai.guardrails.repair_timeout`,
 * passed where it is prompted.
 */
#[UseCheapestModel]
#[MaxSteps(1)]
#[Timeout(15)]
class ReplyRepairAgent implements Agent, Conversational
{
    use Promptable;

    /**
     * @param  list<Message>  $history  the conversation the agent was given
     */
    public function __construct(
        private readonly string $instructions = '',
        private readonly array $history = [],
    ) {}

    public function instructions(): Stringable|string
    {
        return $this->instructions;
    }

    /**
     * @return list<Message>
     */
    public function messages(): iterable
    {
        return $this->history;
    }
}
