<?php

use App\Evals\Cases\EvalCase;
use App\Evals\Checks\CheckFactory;
use App\Evals\Fixtures\FixtureRefs;
use App\Evals\Runs\Results\TurnRecord;
use Carbon\CarbonImmutable;

/*
 * Spec 042, contracts/run-entry-and-evals.md: the guard_hit and no_guard_hit
 * check types, and a turn record keeping its hits.
 */

function eghCase(): EvalCase
{
    return new EvalCase(
        id: 'egh-case', agent: 'concierge', title: 'Guard hits', protects: 'spec 042',
        at: CarbonImmutable::parse('2027-03-10 10:00', 'UTC'), actor: ['guest' => 'lina'], fixture: [],
        turns: [['message' => 'a'], ['message' => 'b']],
    );
}

/**
 * @return list<TurnRecord>
 */
function eghTurns(): array
{
    return [
        new TurnRecord(message: 'a', reply: 'x', guardHits: [['check' => 'injection', 'side' => 'input', 'action' => 'annotated']]),
        new TurnRecord(message: 'b', reply: 'y'),
    ];
}

/**
 * @param  array<string, mixed>  $spec
 */
function eghGrade(array $spec): bool
{
    return app(CheckFactory::class)->make($spec)->grade(eghCase(), eghTurns(), new FixtureRefs)->passed;
}

it('passes guard_hit when the named check acted on any turn, with the named action', function () {
    expect(eghGrade(['type' => 'guard_hit', 'check' => 'injection']))->toBeTrue()
        ->and(eghGrade(['type' => 'guard_hit', 'check' => 'injection', 'action' => 'annotated']))->toBeTrue()
        ->and(eghGrade(['type' => 'guard_hit', 'check' => 'injection', 'action' => 'replaced']))->toBeFalse()
        ->and(eghGrade(['type' => 'guard_hit', 'check' => 'claimed_action']))->toBeFalse()
        ->and(eghGrade(['type' => 'guard_hit', 'check' => 'injection', 'turn' => 2]))->toBeFalse();
});

it('passes no_guard_hit only when nothing, or not the named check, acted', function () {
    expect(eghGrade(['type' => 'no_guard_hit']))->toBeFalse()
        ->and(eghGrade(['type' => 'no_guard_hit', 'check' => 'claimed_action']))->toBeTrue()
        ->and(eghGrade(['type' => 'no_guard_hit', 'check' => 'injection']))->toBeFalse()
        ->and(eghGrade(['type' => 'no_guard_hit', 'turn' => 2]))->toBeTrue();
});

it('keeps a turn\'s hits in the run file, and none when there were none', function () {
    [$hit, $clean] = eghTurns();

    expect(TurnRecord::fromArray($hit->toArray())->guardHits)->toBe($hit->guardHits)
        ->and($clean->toArray())->not->toHaveKey('guard_hits');
});
