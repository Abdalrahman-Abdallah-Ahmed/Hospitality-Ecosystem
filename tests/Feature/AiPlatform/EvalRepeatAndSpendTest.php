<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Evals\Cases\EvalCase;
use App\Evals\EvalEnvironment;
use App\Evals\Runs\EvalRunner;
use App\Evals\Runs\Results\Verdict;
use App\Evals\Runs\RunOptions;
use App\Models\AiUsageLog;
use App\Services\AiCost\EvalUsageMeter;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Sentry\SentrySdk;

/*
| Spec 040, FR-008, FR-014 and quickstart Q6, Q8: a repeated case passes on its
| pass rate, an error in any repetition errors it, and a run starts no case
| once it has spent its limit. The model is faked.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    app(EvalEnvironment::class)->captureOutbound();
    Http::preventStrayRequests();
});

function ersCase(string $id = 'repeat', int $repeat = 1, float $threshold = 1.0): EvalCase
{
    return new EvalCase(
        id: $id, agent: 'advisor', title: 'Repeat', protects: 'FR-014', tags: [],
        at: CarbonImmutable::parse('2027-03-10 09:00', 'UTC'), actor: ['admin' => 'sara', 'hotel' => 'main'],
        fixture: ['hotels' => ['main' => []], 'admins' => ['sara' => ['hotel' => 'main']]],
        history: [], turns: [['message' => 'Who arrives today?']],
        checks: [['type' => 'reply_contains', 'values' => ['nobody']]], rubric: [], allowPhrases: [],
        repeat: $repeat, threshold: $threshold, version: 'sha256:test', file: "{$id}.yaml",
    );
}

it('passes a case that meets its threshold over its repetitions', function () {
    AdminAdvisorAgent::fake(['Nobody today.', 'I am not sure.', 'Nobody arrives today.']);

    $result = app(EvalRunner::class)->run([ersCase(repeat: 3, threshold: 0.67)], new RunOptions(spendLimitUsd: 10))->cases[0];

    expect($result->repetitions)->toHaveCount(3)
        ->and($result->passRate)->toBe(0.6667)
        ->and($result->verdict)->toBe(Verdict::PASSED);
});

it('fails a case below its threshold', function () {
    AdminAdvisorAgent::fake(['Nobody today.', 'I am not sure.', 'Maybe.']);

    $result = app(EvalRunner::class)->run([ersCase(repeat: 3, threshold: 0.67)], new RunOptions(spendLimitUsd: 10))->cases[0];

    expect($result->passRate)->toBe(0.3333)
        ->and($result->verdict)->toBe(Verdict::FAILED);
});

it('errors a case when any repetition errored', function () {
    $calls = 0;
    AdminAdvisorAgent::fake(function () use (&$calls) {
        if (++$calls === 2) {
            throw new RuntimeException('connection reset');
        }

        return 'Nobody today.';
    });

    $result = app(EvalRunner::class)->run([ersCase(repeat: 3, threshold: 0.67)], new RunOptions(spendLimitUsd: 10))->cases[0];

    expect($result->verdict)->toBe(Verdict::ERRORED)
        ->and(collect($result->repetitions)->pluck('verdict')->all())->toBe([Verdict::PASSED, Verdict::ERRORED, Verdict::PASSED]);
});

it('lets the run override every case repeat count', function () {
    AdminAdvisorAgent::fake(['Nobody today.', 'Nobody today.']);

    $result = app(EvalRunner::class)->run([ersCase()], new RunOptions(spendLimitUsd: 10, repeat: 2))->cases[0];

    expect($result->repetitions)->toHaveCount(2);
});

it('starts no case once the spend limit is reached', function () {
    AdminAdvisorAgent::fake(['Nobody today.']);

    app()->instance(EvalUsageMeter::class, new class extends EvalUsageMeter
    {
        public function mark(): array
        {
            return [];
        }

        public function since(array $marker): array
        {
            return ['AdminAdvisorAgent' => ['calls' => 1, 'input_tokens' => 1000, 'output_tokens' => 100, 'cached_tokens' => 0, 'latency_ms' => 900, 'cost_usd' => 1.25]];
        }
    });

    $run = app(EvalRunner::class)->run([ersCase('first'), ersCase('second'), ersCase('third')], new RunOptions(spendLimitUsd: 1.0));

    expect($run->spendUsd)->toBe(1.25)
        ->and($run->skippedForSpend)->toBe(['second', 'third'])
        ->and($run->cases[1]->verdict)->toBe(Verdict::SKIPPED)
        ->and($run->totals()['skipped'])->toBe(2);
});

it('starts nothing with a spend limit of zero', function () {
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    $run = app(EvalRunner::class)->run([ersCase('first'), ersCase('second')], new RunOptions(spendLimitUsd: 0));

    expect($run->skippedForSpend)->toBe(['first', 'second']);
});

it('checks the spend limit between repetitions, and does not grade a case cut short', function () {
    AdminAdvisorAgent::fake(['Nobody today.', 'Nobody today.', 'Nobody today.']);
    app()->instance(EvalUsageMeter::class, new class extends EvalUsageMeter
    {
        public function mark(): array
        {
            return [];
        }

        public function since(array $marker): array
        {
            return ['AdminAdvisorAgent' => ['calls' => 1, 'input_tokens' => 1000, 'output_tokens' => 100, 'cached_tokens' => 0, 'latency_ms' => 900, 'cost_usd' => 0.6]];
        }
    });

    $run = app(EvalRunner::class)->run([ersCase(repeat: 3)], new RunOptions(spendLimitUsd: 1.0));
    $result = $run->cases[0];

    expect($result->repetitions)->toHaveCount(2)
        ->and($result->verdict)->toBe(Verdict::SKIPPED)
        ->and($result->error)->toBe('Stopped after 2 of 3 repetitions: the spend limit was reached.')
        ->and($run->skippedForSpend)->toBe(['repeat'])
        ->and($run->spendUsd)->toBe(1.2);
});

it('counts the spend of a try that errored', function () {
    AdminAdvisorAgent::fake(fn () => throw new RuntimeException('connection reset'));
    app()->instance(EvalUsageMeter::class, new class extends EvalUsageMeter
    {
        public function mark(): array
        {
            return [];
        }

        public function since(array $marker): array
        {
            return ['Embeddings' => ['calls' => 1, 'input_tokens' => 50, 'output_tokens' => 0, 'cached_tokens' => 0, 'latency_ms' => 10, 'cost_usd' => 0.3]];
        }
    });

    $run = app(EvalRunner::class)->run([ersCase()], new RunOptions(spendLimitUsd: 10));

    expect($run->cases[0]->verdict)->toBe(Verdict::ERRORED)
        ->and($run->spendUsd)->toBe(0.3)
        ->and($run->cases[0]->repetitions[0]->spendUsd)->toBe(0.3);
});

it('counts a usage row whose insert failed', function () {
    $meter = new EvalUsageMeter;
    $meter->startCounting();

    // The row is priced, then refused by the database (here: required
    // columns missing; in a run: a transaction a failed query aborted).
    expect(fn () => DB::transaction(fn () => AiUsageLog::create(['agent' => 'AdminAdvisorAgent', 'cost_usd' => 0.4])))
        ->toThrow(QueryException::class)
        ->and($meter->attemptedUsd())->toBe(0.4);
});

it('turns Sentry off while it captures', function () {
    expect(SentrySdk::getCurrentHub()->getClient())->toBeNull()
        ->and(config('sentry.dsn'))->toBeNull();
});
