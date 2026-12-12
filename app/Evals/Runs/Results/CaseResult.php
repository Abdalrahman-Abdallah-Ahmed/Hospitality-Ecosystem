<?php

namespace App\Evals\Runs\Results;

/**
 * The verdict of one case in one run, over all its repetitions
 * (data-model.md, Case Result).
 */
final class CaseResult
{
    /**
     * @param  list<Repetition>  $repetitions
     */
    public function __construct(
        public string $caseId,
        public string $caseVersion,
        public string $agent,
        public float $threshold = 1.0,
        public array $repetitions = [],
        public Verdict $verdict = Verdict::SKIPPED,
        public float $passRate = 0.0,
        public ?string $error = null,
    ) {}

    /**
     * Passed iff pass_rate ≥ threshold and no repetition errored. The rate is
     * compared to two decimals, so "threshold: 0.67" means 2 of 3.
     */
    public function settle(): void
    {
        if ($this->repetitions === []) {
            return;
        }

        $verdicts = collect($this->repetitions)->map(fn (Repetition $repetition) => $repetition->verdict);
        $this->passRate = round($verdicts->filter(fn (Verdict $verdict) => $verdict === Verdict::PASSED)->count() / $verdicts->count(), 4);

        $this->verdict = match (true) {
            $verdicts->contains(Verdict::ERRORED) => Verdict::ERRORED,
            round($this->passRate, 2) >= $this->threshold => Verdict::PASSED,
            default => Verdict::FAILED,
        };
    }

    /**
     * @return array{input_tokens: int, output_tokens: int, cached_tokens: int, steps: int, tool_calls: int, latency_ms: int, cost_usd: float}
     */
    public function agentTotals(): array
    {
        return Usage::sum(collect($this->repetitions)->flatMap->turns->map(fn (TurnRecord $turn) => $turn->totals()));
    }

    /**
     * @return array{input_tokens: int, output_tokens: int, cached_tokens: int, latency_ms: int, cost_usd: float}
     */
    public function judgeTotals(): array
    {
        return Usage::sum(array_map(fn (Repetition $repetition) => $repetition->judge, $this->repetitions), Usage::MODEL);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'case_id' => $this->caseId,
            'case_version' => $this->caseVersion,
            'agent' => $this->agent,
            'verdict' => $this->verdict->value,
            'pass_rate' => $this->passRate,
            'threshold' => $this->threshold,
            'error' => $this->error,
            'repetitions' => array_map(fn (Repetition $repetition) => $repetition->toArray(), $this->repetitions),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            caseId: $data['case_id'],
            caseVersion: $data['case_version'] ?? '',
            agent: $data['agent'] ?? '',
            threshold: (float) ($data['threshold'] ?? 1.0),
            repetitions: array_map(fn (array $repetition) => Repetition::fromArray($repetition), $data['repetitions'] ?? []),
            verdict: Verdict::from($data['verdict']),
            passRate: (float) ($data['pass_rate'] ?? 0.0),
            error: $data['error'] ?? null,
        );
    }
}
