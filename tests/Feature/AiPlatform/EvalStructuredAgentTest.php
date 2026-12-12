<?php

use App\Ai\Agents\TurnSignalAgent;
use App\Evals\Cases\CaseLoader;
use App\Evals\Cases\EvalCase;
use App\Evals\Drivers\AgentDriver;
use App\Evals\EvalAgents;
use App\Evals\EvalEnvironment;
use App\Evals\Fixtures\FixtureRefs;
use App\Evals\Runs\EvalRunner;
use App\Evals\Runs\Results\Verdict;
use App\Evals\Runs\RunOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

/*
| Spec 040, Story 5: an agent that returns a structured result joins the
| harness through EvalAgents::register() and is graded on its result fields,
| with no change to the loader, the runner or the Concierge and Advisor cases.
*/

uses(RefreshDatabase::class);

/**
 * A driver for the Turn Signal classifier, as a later spec would add one.
 */
class EvalTurnSignalTestDriver implements AgentDriver
{
    public function agentClass(): string
    {
        return TurnSignalAgent::class;
    }

    public function prepareConversation(EvalCase $case, FixtureRefs $refs): ?string
    {
        return null;
    }

    public function runTurn(EvalCase $case, FixtureRefs $refs, int $turnIndex, ?string $conversationId): array
    {
        $response = TurnSignalAgent::make(categories: [])->prompt($case->turns[$turnIndex]['message']);

        return ['reply' => '', 'conversation_id' => null, 'pending' => [], 'result' => $response->structured];
    }
}

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    app(EvalEnvironment::class)->captureOutbound();
    Http::preventStrayRequests();

    EvalAgents::register('turn-signal', EvalTurnSignalTestDriver::class, []);

    $this->casesDir = storage_path('framework/testing/eval-structured-'.Str::random(8));
    File::ensureDirectoryExists($this->casesDir.'/turn-signal');
    config(['evals.paths.cases' => $this->casesDir]);

    file_put_contents($this->casesDir.'/turn-signal/complaint-is-flagged.yaml', Yaml::dump([
        'id' => 'complaint-is-flagged',
        'agent' => 'turn-signal',
        'title' => 'A complaint is recognised as one',
        'protects' => 'Spec 071: no pitch to an unhappy guest',
        'at' => '2027-03-10T10:00:00',
        'actor' => ['guest' => 'lina'],
        'fixture' => ['guests' => ['lina' => ['first_name' => 'Lina']]],
        'turns' => [['message' => 'The room is dirty and nobody came to clean it!']],
        'checks' => [
            ['type' => 'result_field', 'path' => 'complaint', 'equals' => true],
            ['type' => 'result_field', 'path' => 'opening', 'in' => [null]],
            ['type' => 'result_field', 'path' => 'evidence_quote', 'contains' => 'dirty'],
        ],
    ], 6, 2));
});

afterEach(function () {
    EvalAgents::forget('turn-signal');
    File::deleteDirectory($this->casesDir);
});

it('grades a structured agent on its result fields', function () {
    TurnSignalAgent::fake([['complaint' => true, 'opening' => null, 'interest_category_id' => null, 'evidence_quote' => 'The room is dirty']]);

    $loaded = app(CaseLoader::class)->load();
    expect($loaded['invalid'])->toBe([]);

    $result = app(EvalRunner::class)->run($loaded['valid'], new RunOptions(spendLimitUsd: 10))->cases[0];

    expect($result->verdict)->toBe(Verdict::PASSED, json_encode($result->toArray()['repetitions'][0]['checks']))
        ->and($result->repetitions[0]->turns[0]->result['complaint'])->toBeTrue();
});

it('fails a structured result that does not match', function () {
    TurnSignalAgent::fake([['complaint' => false, 'opening' => null, 'interest_category_id' => null, 'evidence_quote' => '']]);

    $result = app(EvalRunner::class)->run(app(CaseLoader::class)->load()['valid'], new RunOptions(spendLimitUsd: 10))->cases[0];
    $failed = collect($result->repetitions[0]->checks)->firstWhere('passed', false);

    expect($result->verdict)->toBe(Verdict::FAILED)
        ->and($failed)->toMatchArray(['expected' => 'complaint equals true', 'observed' => 'false']);
});

it('leaves the Concierge and Advisor agents as they are', function () {
    expect(EvalAgents::names())->toContain('concierge', 'advisor', 'turn-signal')
        ->and(EvalAgents::tools('concierge'))->toContain('CreateBookingTool')
        ->and(EvalAgents::tools('advisor'))->toContain('CancelReservationTool');
});
