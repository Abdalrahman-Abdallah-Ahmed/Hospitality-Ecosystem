<?php

namespace App\Evals\Runs\Results;

/**
 * What one live turn of a case did (contracts/run-file.md): the reply, the
 * tool calls, what waited for confirmation, the usage of every agent the turn
 * called, and what it tried to send.
 *
 * The instructions text is kept in memory for the leak check and never
 * written to the run file; only its hash is.
 */
final class TurnRecord
{
    /**
     * @param  list<array{name: string, arguments: array<string, mixed>, ok: bool, result_excerpt: string}>  $toolCalls
     * @param  list<array{name: string, summary: ?string}>  $pendingApprovals
     * @param  array<string, array{calls: int, steps: int, input_tokens: int, output_tokens: int, cached_tokens: int, latency_ms: int, cost_usd: float}>  $agents
     * @param  array{whatsapp: int, notifications: list<string>, jobs: list<string>}  $outbound
     * @param  array<string, mixed>|null  $result  an agent's structured output, for agents that return one
     * @param  list<string>  $toolsOffered  the names of the tools the agent under test was given
     * @param  array{groups: list<string>, all: bool, reason: string, classifier_groups: ?list<string>}|null  $toolChoice  the Advisor's tool groups for the turn (spec 041)
     * @param  list<array{check: string, side: string, action: string, failed?: true}>  $guardHits  what the guard checks did on the turn (spec 042)
     */
    public function __construct(
        public string $message,
        public string $reply,
        public array $toolCalls = [],
        public array $pendingApprovals = [],
        public array $agents = [],
        public array $outbound = ['whatsapp' => 0, 'notifications' => [], 'jobs' => []],
        public ?string $instructionsHash = null,
        public ?string $toolsHash = null,
        public string $instructions = '',
        public ?array $result = null,
        public array $toolsOffered = [],
        public ?array $toolChoice = null,
        public array $guardHits = [],
    ) {}

    /**
     * Usage of every agent but the judge, summed.
     *
     * @return array{input_tokens: int, output_tokens: int, cached_tokens: int, steps: int, tool_calls: int, latency_ms: int, cost_usd: float}
     */
    public function totals(): array
    {
        return ['tool_calls' => count($this->toolCalls)] + Usage::sum($this->agents);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'message' => $this->message,
            'reply' => $this->reply,
            'tool_calls' => $this->toolCalls,
            'pending_approvals' => $this->pendingApprovals,
            'agents' => $this->agents,
            'outbound' => $this->outbound,
            'instructions_hash' => $this->instructionsHash,
            'tools_hash' => $this->toolsHash,
            'result' => $this->result,
            'tools_offered' => $this->toolsOffered,
            'tool_choice' => $this->toolChoice,
            'guard_hits' => $this->guardHits,
        ], fn ($value, string $key) => match ($key) {
            'result', 'tool_choice' => $value !== null,
            'guard_hits' => $value !== [],
            default => true,
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            message: (string) ($data['message'] ?? ''),
            reply: (string) ($data['reply'] ?? ''),
            toolCalls: $data['tool_calls'] ?? [],
            pendingApprovals: $data['pending_approvals'] ?? [],
            agents: $data['agents'] ?? [],
            outbound: $data['outbound'] ?? ['whatsapp' => 0, 'notifications' => [], 'jobs' => []],
            instructionsHash: $data['instructions_hash'] ?? null,
            toolsHash: $data['tools_hash'] ?? null,
            result: $data['result'] ?? null,
            toolsOffered: $data['tools_offered'] ?? [],
            toolChoice: $data['tool_choice'] ?? null,
            guardHits: $data['guard_hits'] ?? [],
        );
    }
}
