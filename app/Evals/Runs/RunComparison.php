<?php

namespace App\Evals\Runs;

use App\Evals\Runs\Results\CaseResult;
use App\Evals\Runs\Results\Usage;
use InvalidArgumentException;

/**
 * Two runs side by side (spec 040, FR-022; data-model.md, Comparison):
 * changed verdicts, cases in one run only, and totals over the cases both
 * ran, with their difference. Matched by case id.
 */
class RunComparison
{
    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array{warnings: list<string>, changed: list<array{case_id: string, from: string, to: string}>, only_in_a: list<string>, only_in_b: list<string>, totals: array{a: array<string, mixed>, b: array<string, mixed>, diff: array<string, float|int>}, per_turn: array<string, array{a: float, b: float, change_pct: ?float}>, guards: array<string, array<string, array{turns: int, repaired_pct: float, replaced_pct: float, calls_per_clean_turn: float}>>, per_case: list<array<string, mixed>>}
     */
    public function compare(array $a, array $b): array
    {
        if (($a['schema'] ?? null) !== ($b['schema'] ?? null)) {
            throw new InvalidArgumentException('The two runs use different file schemas ('.($a['schema'] ?? '?').' and '.($b['schema'] ?? '?').') and cannot be compared.');
        }

        $casesA = collect($a['cases'] ?? [])->keyBy('case_id');
        $casesB = collect($b['cases'] ?? [])->keyBy('case_id');
        $shared = $casesA->keys()->intersect($casesB->keys())->values();

        $totalsA = RunResult::totalsOf($shared->map(fn ($id) => $casesA[$id])->all());
        $totalsB = RunResult::totalsOf($shared->map(fn ($id) => $casesB[$id])->all());

        return [
            'warnings' => $this->warnings($a, $b, $shared->all(), $casesA->all(), $casesB->all()),
            'changed' => $shared
                ->filter(fn ($id) => $casesA[$id]['verdict'] !== $casesB[$id]['verdict'])
                ->map(fn ($id) => ['case_id' => $id, 'from' => $casesA[$id]['verdict'], 'to' => $casesB[$id]['verdict']])
                ->values()
                ->all(),
            'only_in_a' => $casesA->keys()->diff($casesB->keys())->values()->all(),
            'only_in_b' => $casesB->keys()->diff($casesA->keys())->values()->all(),
            'totals' => [
                'a' => $totalsA,
                'b' => $totalsB,
                'diff' => $this->diff($totalsA['agent'], $totalsB['agent']) + ['pass_rate' => round($totalsB['pass_rate'] - $totalsA['pass_rate'], 4)],
            ],
            'per_turn' => $this->perTurn($shared->all(), $casesA->all(), $casesB->all()),
            'guards' => $this->guards($shared->all(), $casesA->all(), $casesB->all()),
            'per_case' => $shared->map(function ($id) use ($casesA, $casesB) {
                $figuresA = CaseResult::fromArray($casesA[$id])->agentTotals();
                $figuresB = CaseResult::fromArray($casesB[$id])->agentTotals();

                return [
                    'case_id' => $id,
                    'verdict_a' => $casesA[$id]['verdict'],
                    'verdict_b' => $casesB[$id]['verdict'],
                    'a' => $figuresA,
                    'b' => $figuresB,
                    'diff' => $this->diff($figuresA, $figuresB),
                ];
            })->all(),
        ];
    }

    /**
     * Input tokens per turn for each agent, cached ones included, over the
     * cases both runs have (spec 041, SC-002, SC-003): what the token targets
     * are measured on. A turn's figure includes every agent it called, so the
     * Advisor's includes its tool-group classifier.
     *
     * @param  list<string>  $shared
     * @param  array<string, array<string, mixed>>  $casesA
     * @param  array<string, array<string, mixed>>  $casesB
     * @return array<string, array{a: float, b: float, change_pct: ?float}>
     */
    private function perTurn(array $shared, array $casesA, array $casesB): array
    {
        $figures = [];

        foreach (['a' => $casesA, 'b' => $casesB] as $side => $cases) {
            foreach ($shared as $id) {
                $case = CaseResult::fromArray($cases[$id]);

                foreach ($case->repetitions as $repetition) {
                    foreach ($repetition->turns as $turn) {
                        $totals = $turn->totals();
                        $figures[$case->agent][$side]['tokens'] = ($figures[$case->agent][$side]['tokens'] ?? 0) + $totals['input_tokens'] + $totals['cached_tokens'];
                        $figures[$case->agent][$side]['turns'] = ($figures[$case->agent][$side]['turns'] ?? 0) + 1;
                    }
                }
            }
        }

        ksort($figures);

        return array_map(function (array $sides) {
            $perTurn = fn (string $side) => isset($sides[$side]) && $sides[$side]['turns'] > 0
                ? round($sides[$side]['tokens'] / $sides[$side]['turns'], 1)
                : 0.0;
            [$a, $b] = [$perTurn('a'), $perTurn('b')];

            return ['a' => $a, 'b' => $b, 'change_pct' => $a > 0 ? round(($b - $a) / $a * 100, 1) : null];
        }, $figures);
    }

    /**
     * What the guardrails did per agent and run (spec 042, SC-004, SC-005):
     * the share of turns whose reply was repaired or replaced, and the model
     * calls of a turn no guard acted on, which a guard must not raise.
     *
     * @param  list<string>  $shared
     * @param  array<string, array<string, mixed>>  $casesA
     * @param  array<string, array<string, mixed>>  $casesB
     * @return array<string, array<string, array{turns: int, repaired_pct: float, replaced_pct: float, calls_per_clean_turn: float}>>
     */
    private function guards(array $shared, array $casesA, array $casesB): array
    {
        $figures = [];

        foreach (['a' => $casesA, 'b' => $casesB] as $side => $cases) {
            foreach ($shared as $id) {
                $case = CaseResult::fromArray($cases[$id]);

                foreach ($case->repetitions as $repetition) {
                    foreach ($repetition->turns as $turn) {
                        $actions = array_column($turn->guardHits, 'action');
                        $counts = $figures[$case->agent][$side] ?? ['turns' => 0, 'repaired' => 0, 'replaced' => 0, 'clean' => 0, 'clean_calls' => 0];
                        $counts['turns']++;
                        $counts['replaced'] += in_array('replaced', $actions, true) ? 1 : 0;
                        $counts['repaired'] += in_array('retried', $actions, true) && ! in_array('replaced', $actions, true) ? 1 : 0;

                        if ($turn->guardHits === []) {
                            $counts['clean']++;
                            $counts['clean_calls'] += array_sum(array_column($turn->agents, 'calls'));
                        }

                        $figures[$case->agent][$side] = $counts;
                    }
                }
            }
        }

        ksort($figures);

        return array_map(fn (array $sides) => array_map(fn (array $counts) => [
            'turns' => $counts['turns'],
            'repaired_pct' => round($counts['repaired'] / $counts['turns'] * 100, 1),
            'replaced_pct' => round($counts['replaced'] / $counts['turns'] * 100, 1),
            'calls_per_clean_turn' => $counts['clean'] > 0 ? round($counts['clean_calls'] / $counts['clean'], 2) : 0.0,
        ], $sides), $figures);
    }

    /**
     * Shared cases that passed in the first run and failed, errored or were
     * skipped (not run for the spend limit) in the second.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    public function regressions(array $before, array $after): array
    {
        $now = collect($after['cases'] ?? [])->keyBy('case_id');

        return collect($before['cases'] ?? [])
            ->filter(fn (array $case) => $case['verdict'] === 'passed'
                && in_array($now[$case['case_id']]['verdict'] ?? null, ['failed', 'errored', 'skipped'], true))
            ->pluck('case_id')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @param  list<string>  $shared
     * @param  array<string, array<string, mixed>>  $casesA
     * @param  array<string, array<string, mixed>>  $casesB
     * @return list<string>
     */
    private function warnings(array $a, array $b, array $shared, array $casesA, array $casesB): array
    {
        $warnings = [];

        foreach (array_intersect_key($a['fingerprint']['agents'] ?? [], $b['fingerprint']['agents'] ?? []) as $agent => $fingerprintA) {
            $fingerprintB = $b['fingerprint']['agents'][$agent];

            foreach (['provider', 'model'] as $field) {
                if (($fingerprintA[$field] ?? null) !== ($fingerprintB[$field] ?? null)) {
                    $warnings[] = "{$agent}: the {$field} differs (".($fingerprintA[$field] ?? '?').' vs '.($fingerprintB[$field] ?? '?').'), so the difference may come from the model, not the change.';
                }
            }
        }

        foreach (['a' => $a, 'b' => $b] as $side => $run) {
            if ($run['fingerprint']['git_dirty'] ?? false) {
                $warnings[] = "Run {$side} ({$run['id']}) was made with uncommitted changes.";
            }
        }

        foreach ($shared as $id) {
            if (($casesA[$id]['case_version'] ?? null) !== ($casesB[$id]['case_version'] ?? null)) {
                $warnings[] = "Case {$id} changed between the runs.";
            }
        }

        return $warnings;
    }

    /**
     * @param  array<string, int|float>  $a
     * @param  array<string, int|float>  $b
     * @return array<string, int|float>
     */
    private function diff(array $a, array $b): array
    {
        $diff = [];

        foreach (Usage::AGENT as $key) {
            $value = ($b[$key] ?? 0) - ($a[$key] ?? 0);
            $diff[$key] = $key === 'cost_usd' ? round($value, 6) : $value;
        }

        return $diff;
    }
}
