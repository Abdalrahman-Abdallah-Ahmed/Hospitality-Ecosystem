<?php

namespace App\Evals\Drivers;

use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureRefs;

/**
 * Runs one live turn of a case against one agent.
 *
 * A driver must use the agent's production entry point (the WhatsApp job, the
 * advisor turn…), so the turn is what a real guest or admin would get: the
 * same instructions, tools, guards, memory, cost context and audit actor. It
 * must not prompt the agent in a way production never does.
 */
interface AgentDriver
{
    /**
     * The agent class whose instructions and tools the run fingerprints.
     *
     * @return class-string
     */
    public function agentClass(): string;

    /**
     * The conversation the case's recorded history is written to, or null
     * when the agent starts its own on the first turn.
     */
    public function prepareConversation(EvalCase $case, FixtureRefs $refs): ?string;

    /**
     * @return array{reply: string, conversation_id: ?string, pending: list<array{name: string, summary: ?string}>, result?: array<string, mixed>}
     */
    public function runTurn(EvalCase $case, FixtureRefs $refs, int $turnIndex, ?string $conversationId): array;
}
