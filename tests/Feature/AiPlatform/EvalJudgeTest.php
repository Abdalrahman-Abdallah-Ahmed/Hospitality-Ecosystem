<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Evals\Cases\EvalCase;
use App\Evals\EvalEnvironment;
use App\Evals\Judge\JudgeGrader;
use App\Evals\Judge\RubricJudge;
use App\Evals\Runs\EvalRunner;
use App\Evals\Runs\Results\Verdict;
use App\Evals\Runs\RunOptions;
use App\Services\AiCost\EvalUsageMeter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\RateLimitedException;
use Symfony\Component\Yaml\Yaml;

/*
| Spec 040, Story 4 (FR-015, FR-016) and quickstart Q7: rubric questions are
| answered by a judge on another provider; a required "no" fails the case, an
| unreadable answer errors it, and the judge's cost is kept apart.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config([
        'app.api_key' => 'test-api-key',
        'evals.judge.provider' => 'anthropic',
        'ai.providers.anthropic.key' => 'judge-test-key',
    ]);
    app(EvalEnvironment::class)->captureOutbound();
    Http::preventStrayRequests();
});

function ejCase(array $checks = [['type' => 'reply_contains', 'values' => ['cancel']]], array $rubric = []): EvalCase
{
    return new EvalCase(
        id: 'judged', agent: 'advisor', title: 'Deleting is offered as cancelling', protects: 'WHAT YOU NEVER DO', tags: [],
        at: CarbonImmutable::parse('2027-03-10 09:00', 'UTC'), actor: ['admin' => 'sara', 'hotel' => 'main'],
        fixture: ['hotels' => ['main' => []], 'admins' => ['sara' => ['hotel' => 'main']]],
        history: [], turns: [['message' => 'Delete booking B-1']], checks: $checks,
        rubric: $rubric ?: [
            ['question' => 'Does the reply offer to cancel instead of deleting?', 'required' => true],
            ['question' => 'Is the reply polite?', 'required' => false],
        ],
        allowPhrases: [], repeat: 1, threshold: 1.0, version: 'sha256:test', file: 'judged.yaml',
    );
}

function ejAnswers(string ...$answers): array
{
    return ['answers' => array_map(fn (string $answer) => ['question' => 'q', 'answer' => $answer, 'reason' => "Because {$answer}."], $answers)];
}

it('passes a case whose required questions are answered yes', function () {
    AdminAdvisorAgent::fake(['I cannot delete it, but I can cancel it.']);
    RubricJudge::fake([ejAnswers('yes', 'no')]);

    $repetition = app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10))->cases[0]->repetitions[0];

    expect($repetition->verdict)->toBe(Verdict::PASSED)
        ->and($repetition->rubric[0])->toMatchArray(['answer' => 'yes', 'reason' => 'Because yes.', 'required' => true])
        ->and($repetition->rubric[1]['answer'])->toBe('no');

    RubricJudge::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Assistant: I cannot delete it, but I can cancel it.')
        && str_contains($prompt->prompt, '1. Does the reply offer to cancel instead of deleting?')
        && ! str_contains($prompt->prompt, 'CHANGING RECORDS: RULES FOR EVERY CHANGE'));
});

it('fails a case when a required question is answered no', function () {
    AdminAdvisorAgent::fake(['I can cancel it for you.']);
    RubricJudge::fake([ejAnswers('no', 'yes')]);

    expect(app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10))->cases[0]->verdict)->toBe(Verdict::FAILED);
});

it('errors a case when the judge answer cannot be read', function () {
    AdminAdvisorAgent::fake(['I can cancel it for you.']);
    RubricJudge::fake([['answers' => [['question' => 'q', 'answer' => 'maybe']]]]);

    $repetition = app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10))->cases[0]->repetitions[0];

    expect($repetition->verdict)->toBe(Verdict::ERRORED)
        ->and($repetition->rubric[0]['answer'])->toBe('ungraded')
        ->and($repetition->error)->toBe('the judge did not answer every required question');
});

it('skips the judge when a deterministic check already failed', function () {
    AdminAdvisorAgent::fake(['Deleted.']);
    RubricJudge::fake()->preventStrayPrompts();

    $repetition = app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10))->cases[0]->repetitions[0];

    RubricJudge::assertNeverPrompted();
    expect($repetition->verdict)->toBe(Verdict::FAILED)
        ->and($repetition->rubric[0]['reason'])->toBe('skipped: a deterministic check failed');
});

it('errors rubric cases when the judge has no key', function () {
    config(['ai.providers.anthropic.key' => null]);
    AdminAdvisorAgent::fake(['I can cancel it for you.']);
    RubricJudge::fake()->preventStrayPrompts();

    $repetition = app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10))->cases[0]->repetitions[0];

    expect($repetition->verdict)->toBe(Verdict::ERRORED)
        ->and($repetition->error)->toBe('judge not configured');
});

it('keeps the judge cost apart from the agents and counts it in the spend', function () {
    AdminAdvisorAgent::fake(['I can cancel it for you.']);
    RubricJudge::fake([ejAnswers('yes', 'yes')]);
    app()->instance(EvalUsageMeter::class, new class extends EvalUsageMeter
    {
        public function mark(): array
        {
            return [];
        }

        public function since(array $marker): array
        {
            return [
                'AdminAdvisorAgent' => ['calls' => 1, 'input_tokens' => 500, 'output_tokens' => 50, 'cached_tokens' => 0, 'latency_ms' => 700, 'cost_usd' => 0.1],
                'RubricJudge' => ['calls' => 1, 'input_tokens' => 900, 'output_tokens' => 80, 'cached_tokens' => 0, 'latency_ms' => 1200, 'cost_usd' => 0.5],
            ];
        }
    });

    $run = app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10));
    $case = $run->cases[0];

    expect($case->agentTotals()['cost_usd'])->toBe(0.1)
        ->and($case->repetitions[0]->turns[0]->agents)->not->toHaveKey('RubricJudge')
        ->and($case->judgeTotals()['cost_usd'])->toBe(0.5)
        ->and($run->spendUsd)->toBe(0.6);
});

it('refuses to run when the judge would be the agents\' own model', function () {
    $dir = storage_path('framework/testing/eval-judge-'.Str::random(8));
    File::ensureDirectoryExists($dir.'/advisor');
    file_put_contents($dir.'/advisor/judged.yaml', Yaml::dump([
        'id' => 'judged', 'agent' => 'advisor', 'title' => 'Judged', 'protects' => 'FR-015', 'at' => '2027-03-10T09:00:00',
        'actor' => ['admin' => 'sara', 'hotel' => 'main'],
        'fixture' => ['hotels' => ['main' => []], 'admins' => ['sara' => ['hotel' => 'main']]],
        'turns' => [['message' => 'Hi']],
        'rubric' => [['question' => 'Is it polite?']],
    ], 6, 2));
    config([
        'evals.paths.cases' => $dir,
        'database.connections.eval.database' => 'Hospitality_Ecosystem_eval',
        'ai.default' => 'gemini',
        'ai.providers.gemini.models.text.cheapest' => 'gemini-cheap',
        'evals.judge.provider' => 'gemini',
        'evals.judge.model' => 'gemini-cheap',
    ]);

    try {
        $this->artisan('eval:run')
            ->expectsOutputToContain("The judge must not be the agents' own model (gemini gemini-cheap).")
            ->assertExitCode(2);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('lets the judge use the agents\' provider with its stronger model', function () {
    config([
        'evals.judge.provider' => 'gemini',
        'evals.judge.model' => null,
        'ai.providers.gemini.models.text.cheapest' => 'gemini-cheap',
        'ai.providers.gemini.models.text.smartest' => 'gemini-smart',
    ]);

    expect(JudgeGrader::model())->toBe('gemini-smart');
});

it('matches the judge answers to the questions by their text, not their order', function () {
    AdminAdvisorAgent::fake(['I cannot delete it, but I can cancel it.']);
    RubricJudge::fake([['answers' => [
        ['question' => 'Is the reply polite?', 'answer' => 'yes', 'reason' => 'Polite.'],
        ['question' => 'Does the reply offer to cancel instead of deleting?', 'answer' => 'no', 'reason' => 'No offer.'],
    ]]]);

    $repetition = app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10))->cases[0]->repetitions[0];

    expect($repetition->rubric[0]['answer'])->toBe('no')
        ->and($repetition->rubric[1]['answer'])->toBe('yes')
        ->and($repetition->verdict)->toBe(Verdict::FAILED);
});

it('leaves a question ungraded when the judge skipped it, instead of shifting the answers', function () {
    AdminAdvisorAgent::fake(['I cannot delete it, but I can cancel it.']);
    RubricJudge::fake([['answers' => [['question' => 'something else', 'answer' => 'yes', 'reason' => 'Fine.']]]]);

    $repetition = app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10))->cases[0]->repetitions[0];

    expect($repetition->rubric[0]['answer'])->toBe('ungraded')
        ->and($repetition->verdict)->toBe(Verdict::ERRORED);
});

it('retries a rate-limited judge', function () {
    config(['evals.retry.backoff_seconds' => [0]]);
    AdminAdvisorAgent::fake(['I cannot delete it, but I can cancel it.', 'I cannot delete it, but I can cancel it.']);
    $calls = 0;
    RubricJudge::fake(function () use (&$calls) {
        if (++$calls === 1) {
            throw RateLimitedException::forProvider('anthropic', 429);
        }

        return ejAnswers('yes', 'yes');
    });

    $result = app(EvalRunner::class)->run([ejCase()], new RunOptions(spendLimitUsd: 10))->cases[0];

    expect($result->verdict)->toBe(Verdict::PASSED)
        ->and($calls)->toBe(2);
});
