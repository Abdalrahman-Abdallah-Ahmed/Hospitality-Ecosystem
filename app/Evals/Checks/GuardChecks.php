<?php

namespace App\Evals\Checks;

use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureRefs;
use App\Evals\Runs\Results\TurnRecord;

/**
 * Checks on what the guardrails did (spec 042, contracts/run-entry-and-evals.md):
 * `guard_hit` passes when the named check acted (with the named action, if
 * given); `no_guard_hit` when nothing acted (or not the named check). Without
 * `turn` they look at every turn, so a case need not know which turn a hit
 * falls on.
 */
class GuardChecks extends TurnCheck
{
    public function grade(EvalCase $case, array $turns, FixtureRefs $refs): CheckResult
    {
        $hits = $this->hits($turns);
        $matching = array_filter($hits, fn (array $hit) => (! isset($this->spec['check']) || $hit['check'] === $this->spec['check'])
            && (! isset($this->spec['action']) || $hit['action'] === $this->spec['action']));

        $what = trim(($this->spec['check'] ?? 'any check').' '.($this->spec['action'] ?? ''));
        $observed = $hits === [] ? 'no hits' : implode(', ', array_map(fn (array $hit) => "{$hit['check']} {$hit['action']}", $hits));

        return match ($this->type()) {
            'guard_hit' => $this->outcome($turns, $matching !== [], "{$what} acted", $observed),
            'no_guard_hit' => $this->outcome($turns, $matching === [], "{$what} did not act", $observed),
        };
    }

    /**
     * @param  list<TurnRecord>  $turns
     * @return list<array<string, mixed>>
     */
    private function hits(array $turns): array
    {
        $scope = isset($this->spec['turn']) ? [$this->turn($turns)] : $turns;

        return array_merge([], ...array_map(fn (TurnRecord $turn) => $turn->guardHits, array_values($scope)));
    }

    /**
     * @param  list<TurnRecord>  $turns
     */
    private function outcome(array $turns, bool $passed, string $expected, string $observed): CheckResult
    {
        return new CheckResult($this->type(), isset($this->spec['turn']) ? $this->turnNumber($turns) : null, $passed, $expected, $observed);
    }
}
