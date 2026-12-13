<?php

use App\Evals\Runs\RunComparison;

/*
| Spec 041, SC-002 and SC-003: eval:compare reports input tokens per turn,
| cached ones included, per agent, with the change from run A to run B.
*/

/**
 * A saved case with one repetition of the given turns, each turn's agents
 * using the given input and cached tokens.
 *
 * @param  list<array{0: int, 1: int}>  $turns  [input, cached] per turn
 */
function ectCase(string $id, string $agent, array $turns, string $verdict = 'passed'): array
{
    return [
        'case_id' => $id,
        'case_version' => 'sha256:x',
        'agent' => $agent,
        'verdict' => $verdict,
        'repetitions' => [[
            'verdict' => $verdict,
            'turns' => array_map(fn (array $tokens) => [
                'message' => 'm',
                'reply' => 'r',
                'agents' => ['AnyAgent' => ['calls' => 1, 'steps' => 1, 'input_tokens' => $tokens[0], 'output_tokens' => 10, 'cached_tokens' => $tokens[1], 'latency_ms' => 5, 'cost_usd' => 0.001]],
            ], $turns),
        ]],
    ];
}

function ectRun(string $id, array $cases): array
{
    return ['schema' => 1, 'id' => $id, 'fingerprint' => ['agents' => [], 'git_dirty' => false], 'cases' => $cases];
}

it('reports input plus cached tokens per turn for each agent, and the change', function () {
    $a = ectRun('a', [
        ectCase('adv-1', 'advisor', [[8000, 4000], [6000, 2000]]),
        ectCase('con-1', 'concierge', [[3000, 1000]]),
    ]);
    $b = ectRun('b', [
        ectCase('adv-1', 'advisor', [[3000, 3000], [2000, 0]]),
        ectCase('con-1', 'concierge', [[3000, 600]]),
    ]);

    $perTurn = app(RunComparison::class)->compare($a, $b)['per_turn'];

    expect($perTurn['advisor'])->toBe(['a' => 10000.0, 'b' => 4000.0, 'change_pct' => -60.0])
        ->and($perTurn['concierge'])->toBe(['a' => 4000.0, 'b' => 3600.0, 'change_pct' => -10.0]);
});

it('counts only the cases both runs have', function () {
    $a = ectRun('a', [ectCase('adv-1', 'advisor', [[1000, 0]]), ectCase('adv-only-a', 'advisor', [[90000, 0]])]);
    $b = ectRun('b', [ectCase('adv-1', 'advisor', [[500, 0]])]);

    expect(app(RunComparison::class)->compare($a, $b)['per_turn']['advisor'])
        ->toBe(['a' => 1000.0, 'b' => 500.0, 'change_pct' => -50.0]);
});
