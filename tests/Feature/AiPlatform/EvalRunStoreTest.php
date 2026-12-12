<?php

use App\Evals\Runs\RunComparison;
use App\Evals\Runs\RunStore;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
| Spec 040, Story 2 (FR-021, FR-022, FR-023) and quickstart Q11–Q13: runs are
| saved, compared case by case, and a run becomes the committed baseline.
*/

beforeEach(function () {
    $this->evalDir = storage_path('framework/testing/evals-'.Str::random(8));
    config([
        'evals.paths.runs' => $this->evalDir.'/runs',
        'evals.paths.baselines' => $this->evalDir.'/baselines',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->evalDir);
});

/**
 * A saved run with one turn per case.
 *
 * @param  array<string, string|array{0: string, 1: int}>  $cases  case id → verdict, or [verdict, input tokens]
 * @return array<string, mixed>
 */
function esRun(string $id, array $cases, array $agentFingerprint = [], array $options = [], int $schema = 1): array
{
    $caseRows = [];

    foreach ($cases as $caseId => $spec) {
        [$verdict, $tokens] = is_array($spec) ? $spec : [$spec, 1000];

        $caseRows[] = [
            'case_id' => $caseId,
            'case_version' => 'sha256:v1',
            'agent' => 'concierge',
            'verdict' => $verdict,
            'pass_rate' => $verdict === 'passed' ? 1.0 : 0.0,
            'threshold' => 1.0,
            'error' => null,
            'repetitions' => [[
                'verdict' => $verdict,
                'error' => null,
                'turns' => [[
                    'message' => 'Hi',
                    'reply' => 'Hello',
                    'tool_calls' => [],
                    'pending_approvals' => [],
                    'agents' => ['GuestConciergeAgent' => ['calls' => 1, 'steps' => 2, 'input_tokens' => $tokens, 'output_tokens' => 100, 'cached_tokens' => 0, 'latency_ms' => 800, 'cost_usd' => $tokens / 1000000]],
                    'outbound' => ['whatsapp' => 1, 'notifications' => [], 'jobs' => []],
                    'instructions_hash' => 'h1',
                    'tools_hash' => 't1',
                ]],
                'checks' => [],
                'rubric' => [],
                'judge' => ['input_tokens' => 0, 'output_tokens' => 0, 'cached_tokens' => 0, 'latency_ms' => 0, 'cost_usd' => 0.0],
            ]],
        ];
    }

    return [
        'schema' => $schema,
        'id' => $id,
        'started_at' => '2026-12-12T10:00:00+00:00',
        'finished_at' => '2026-12-12T10:05:00+00:00',
        'finished_at' => '2026-12-12T10:05:00+00:00',
        'fingerprint' => [
            'git_commit' => 'abc1234',
            'git_dirty' => false,
            'judge' => ['provider' => 'anthropic', 'model' => null],
            'agents' => ['concierge' => [...['provider' => 'openai', 'model' => 'cheap-model', 'instructions_hash' => 'x', 'tools_hash' => 'y'], ...$agentFingerprint]],
        ],
        'options' => ['model_override' => false, 'agents' => [], ...$options],
        'totals' => [],
        'skipped_for_spend' => [],
        'cases' => $caseRows,
    ];
}

it('lists changed verdicts, cases in one run only, and totals over shared cases', function () {
    $a = esRun('a', ['one' => ['passed', 1000], 'two' => ['passed', 2000], 'gone' => 'passed']);
    $b = esRun('b', ['one' => ['passed', 800], 'two' => ['failed', 1500], 'new' => 'failed']);

    $result = app(RunComparison::class)->compare($a, $b);

    expect($result['changed'])->toBe([['case_id' => 'two', 'from' => 'passed', 'to' => 'failed']])
        ->and($result['only_in_a'])->toBe(['gone'])
        ->and($result['only_in_b'])->toBe(['new'])
        ->and($result['totals']['a']['agent']['input_tokens'])->toBe(3000)
        ->and($result['totals']['b']['agent']['input_tokens'])->toBe(2300)
        ->and($result['totals']['diff']['input_tokens'])->toBe(-700)
        ->and($result['totals']['diff']['pass_rate'])->toBe(-0.5)
        ->and(collect($result['per_case'])->firstWhere('case_id', 'one')['diff']['input_tokens'])->toBe(-200)
        ->and($result['warnings'])->toBe([]);
});

it('warns when the runs used different models, uncommitted code or changed cases', function () {
    $a = esRun('a', ['one' => 'passed']);
    $b = esRun('b', ['one' => 'passed'], ['model' => 'stronger-model']);
    $b['fingerprint']['git_dirty'] = true;
    $b['cases'][0]['case_version'] = 'sha256:v2';

    $warnings = implode("\n", app(RunComparison::class)->compare($a, $b)['warnings']);

    expect($warnings)->toContain('concierge: the model differs (cheap-model vs stronger-model)')
        ->toContain('Run b (b) was made with uncommitted changes.')
        ->toContain('Case one changed between the runs.');
});

it('refuses to compare runs of different file schemas', function () {
    app(RunComparison::class)->compare(esRun('a', ['one' => 'passed']), esRun('b', ['one' => 'passed'], schema: 2));
})->throws(InvalidArgumentException::class, 'different file schemas');

it('names the cases that passed before and fail or error now', function () {
    $regressions = app(RunComparison::class)->regressions(
        esRun('a', ['one' => 'passed', 'two' => 'passed', 'three' => 'failed']),
        esRun('b', ['one' => 'failed', 'two' => 'passed', 'three' => 'passed']),
    );

    expect($regressions)->toBe(['one']);
});

it('marks a baseline file for one agent and lists it', function () {
    $store = app(RunStore::class);
    $store->save(esRun('20261212-100000-concierge-abcd', ['one' => 'passed', 'two' => 'failed']));

    $this->artisan('eval:baseline', ['run' => '20261212-100000-concierge-abcd'])
        ->expectsOutputToContain('Written: ')
        ->assertExitCode(0);

    $baseline = $store->baseline('concierge');

    expect($baseline['baseline']['source_run_id'])->toBe('20261212-100000-concierge-abcd')
        ->and($baseline['cases'])->toHaveCount(2)
        ->and($baseline['totals']['passed'])->toBe(1)
        ->and(File::exists(config('evals.paths.baselines').'/concierge.json'))->toBeTrue();

    $this->artisan('eval:list')->expectsOutputToContain('20261212-100000-concierge-abcd')->assertExitCode(0);
});

it('refuses a baseline with errored cases, or made on another model without --force', function () {
    $store = app(RunStore::class);
    $store->save(esRun('errored-run', ['one' => 'passed', 'two' => 'errored']));
    $store->save(esRun('override-run', ['one' => 'passed'], options: ['model_override' => true]));

    $this->artisan('eval:baseline', ['run' => 'errored-run'])->expectsOutputToContain('these cases did not finish: two')->assertExitCode(1);
    $this->artisan('eval:baseline', ['run' => 'override-run'])->expectsOutputToContain('does not measure production')->assertExitCode(1);
    $this->artisan('eval:baseline', ['run' => 'override-run', '--force' => true])->assertExitCode(0);

    expect($store->baseline('concierge')['baseline']['source_run_id'])->toBe('override-run');
});

it('exits 1 from eval:compare when a case went from passed to failed', function () {
    $store = app(RunStore::class);
    $store->save(esRun('20261212-090000-concierge-aaaa', ['one' => 'passed']));
    $store->markBaseline(esRun('20261212-090000-concierge-aaaa', ['one' => 'passed']), 'concierge');
    $store->save(esRun('20261212-100000-concierge-bbbb', ['one' => 'failed']));

    $this->artisan('eval:compare', ['a' => '20261212-100000-concierge-bbbb'])
        ->expectsOutputToContain('passed')
        ->assertExitCode(1);

    $this->artisan('eval:compare', ['a' => '20261212-090000-concierge-aaaa', 'b' => '20261212-090000-concierge-aaaa'])
        ->expectsOutputToContain('No case changed its verdict.')
        ->assertExitCode(0);
});

it('shows a saved run case by case', function () {
    app(RunStore::class)->save(esRun('shown-run', ['one' => 'passed']));

    $this->artisan('eval:show', ['run' => 'shown-run', '--case' => 'one'])
        ->expectsOutputToContain('Reply:')
        ->assertExitCode(0);
});

it('names a case that passed before and was skipped for the spend limit now', function () {
    $regressions = app(RunComparison::class)->regressions(
        esRun('a', ['one' => 'passed', 'two' => 'passed']),
        esRun('b', ['one' => 'skipped', 'two' => 'passed']),
    );

    expect($regressions)->toBe(['one']);
});

it('refuses an interrupted run as a baseline unless forced', function () {
    $store = app(RunStore::class);
    $store->save(['finished_at' => null] + esRun('interrupted-run', ['one' => 'passed']));

    $this->artisan('eval:baseline', ['run' => 'interrupted-run'])->expectsOutputToContain('did not finish')->assertExitCode(1);
    $this->artisan('eval:baseline', ['run' => 'interrupted-run', '--force' => true])->assertExitCode(0);
});

it('refuses a run id that would leave the runs folder', function (string $id) {
    expect(fn () => app(RunStore::class)->load($id))->toThrow(InvalidArgumentException::class, 'is not a run id');
})->with(['../../../composer', 'baseline:../concierge', 'a/b']);
