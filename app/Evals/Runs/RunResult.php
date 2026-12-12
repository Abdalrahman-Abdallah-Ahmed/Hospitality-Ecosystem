<?php

namespace App\Evals\Runs;

use App\Evals\Runs\Results\CaseResult;
use App\Evals\Runs\Results\Usage;
use App\Evals\Runs\Results\Verdict;

/**
 * The cases of one run as they finish, and what the run spent.
 */
final class RunResult
{
    /** @var list<CaseResult> */
    public array $cases = [];

    /** @var list<string> */
    public array $skippedForSpend = [];

    public float $spendUsd = 0.0;

    /**
     * The totals of saved cases, as a run file holds them.
     *
     * @param  list<array<string, mixed>>  $cases
     * @return array<string, mixed>
     */
    public static function totalsOf(array $cases): array
    {
        $run = new self;
        $run->cases = array_map(fn (array $case) => CaseResult::fromArray($case), $cases);

        return $run->totals();
    }

    /**
     * @return array<string, mixed>
     */
    public function totals(): array
    {
        $counts = collect(Verdict::cases())->mapWithKeys(fn (Verdict $verdict) => [$verdict->value => 0])->all();

        foreach ($this->cases as $case) {
            $counts[$case->verdict->value]++;
        }

        $graded = $counts['passed'] + $counts['failed'] + $counts['errored'];

        return [
            'cases' => count($this->cases),
            ...$counts,
            'pass_rate' => $graded === 0 ? 0.0 : round($counts['passed'] / $graded, 4),
            'agent' => Usage::sum(array_map(fn (CaseResult $case) => $case->agentTotals(), $this->cases)),
            'judge' => Usage::sum(array_map(fn (CaseResult $case) => $case->judgeTotals(), $this->cases), Usage::MODEL),
        ];
    }
}
