<?php

namespace App\Evals\Runs\Results;

/**
 * One try of a case: its turns, how each check and rubric question was
 * graded, what the judge cost, and what the whole try spent (spend_usd:
 * every model call, the fixture's embeddings and any retried try included).
 */
final class Repetition
{
    /**
     * @param  list<TurnRecord>  $turns
     * @param  list<array{type: string, turn: ?int, passed: bool, expected: ?string, observed: ?string}>  $checks
     * @param  list<array{question: string, required: bool, answer: string, reason: ?string}>  $rubric
     * @param  array{input_tokens: int, output_tokens: int, cached_tokens: int, latency_ms: int, cost_usd: float}  $judge
     */
    public function __construct(
        public Verdict $verdict = Verdict::PASSED,
        public ?string $error = null,
        public array $turns = [],
        public array $checks = [],
        public array $rubric = [],
        public array $judge = [],
        public float $spendUsd = 0.0,
    ) {
        $this->judge = $judge ?: Usage::zero(Usage::MODEL);
    }

    /**
     * The verdict from the checks and the rubric: errored > failed > passed.
     * An error already set (an exception, an ungraded required question) stays.
     */
    public function settle(): void
    {
        if ($this->verdict === Verdict::ERRORED) {
            return;
        }

        $failed = collect($this->checks)->contains(fn (array $check) => ! $check['passed'])
            || collect($this->rubric)->contains(fn (array $answer) => $answer['required'] && $answer['answer'] === 'no');

        $this->verdict = $failed ? Verdict::FAILED : Verdict::PASSED;
    }

    public function fail(string $error): void
    {
        $this->verdict = Verdict::ERRORED;
        $this->error = $error;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'verdict' => $this->verdict->value,
            'error' => $this->error,
            'turns' => array_map(fn (TurnRecord $turn) => $turn->toArray(), $this->turns),
            'checks' => $this->checks,
            'rubric' => $this->rubric,
            'judge' => $this->judge,
            'spend_usd' => $this->spendUsd,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            verdict: Verdict::from($data['verdict']),
            error: $data['error'] ?? null,
            turns: array_map(fn (array $turn) => TurnRecord::fromArray($turn), $data['turns'] ?? []),
            checks: $data['checks'] ?? [],
            rubric: $data['rubric'] ?? [],
            judge: $data['judge'] ?? [],
            spendUsd: (float) ($data['spend_usd'] ?? 0.0),
        );
    }
}
