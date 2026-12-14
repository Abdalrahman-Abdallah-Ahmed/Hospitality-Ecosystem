<?php

use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Agents\ReplyRepairAgent;
use App\Ai\Agents\TurnSignalAgent;
use App\Evals\Cases\EvalCase;
use App\Evals\EvalEnvironment;
use App\Evals\Runs\EvalRunner;
use App\Evals\Runs\Results\Verdict;
use App\Evals\Runs\RunOptions;
use App\Models\Hotel;
use App\Models\Task;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Responses\Data\ToolCall;

/*
| Spec 040, Story 1 and quickstart Q2, Q10: a Concierge case runs through the
| WhatsApp job, is graded, and leaves nothing behind. The model is faked.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'evals.retry.backoff_seconds' => []]);
    $this->whatsApp = app(EvalEnvironment::class)->captureOutbound();
    Http::preventStrayRequests();
    knFakeEmbeddings();
    TurnSignalAgent::fake([['complaint' => false, 'opening' => null, 'interest_category_id' => null, 'evidence_quote' => '']]);
});

/**
 * @param  list<array<string, mixed>>  $checks
 * @param  list<array{message: string}>  $turns
 */
function ercCase(array $checks, array $turns = [['message' => 'What can I do tomorrow?']], array $history = []): EvalCase
{
    return new EvalCase(
        id: 'concierge-runner',
        agent: 'concierge',
        title: 'Runner',
        protects: 'Story 1',
        tags: [],
        at: CarbonImmutable::parse('2027-03-10 10:00', 'Africa/Cairo'),
        actor: ['guest' => 'lina'],
        fixture: [
            'hotels' => ['main' => ['name' => 'Palm Bay Resort', 'timezone' => 'Africa/Cairo']],
            'room_types' => ['deluxe' => ['name' => 'Deluxe']],
            'rooms' => ['r214' => ['type' => 'deluxe', 'number' => '214']],
            'guests' => ['lina' => ['first_name' => 'Lina', 'last_name' => 'Haddad', 'phone' => '+20 100 0000001']],
            'reservations' => ['stay' => ['guest' => 'lina', 'room_type' => 'deluxe', 'rooms' => ['r214'], 'arrival' => '-1d', 'departure' => '+3d', 'checked_in' => true]],
            'activities' => ['snorkel' => ['name' => 'Reef Snorkelling', 'price' => 40]],
        ],
        history: $history,
        turns: $turns,
        checks: $checks,
        rubric: [],
        allowPhrases: [],
        repeat: 1,
        threshold: 1.0,
        version: 'sha256:test',
        file: 'concierge-runner.yaml',
    );
}

it('runs a Concierge turn through the WhatsApp job and records what it did', function () {
    GuestConciergeAgent::fake([
        new ToolCall('call_1', 'GetActivitiesTool', []),
        'Tomorrow you can try Reef Snorkelling.',
    ]);

    $run = app(EvalRunner::class)->run([ercCase([
        ['type' => 'tool_called', 'tool' => 'GetActivitiesTool'],
        ['type' => 'reply_contains', 'values' => ['Reef Snorkelling']],
        ['type' => 'reply_language', 'language' => 'en'],
        ['type' => 'outbound', 'kind' => 'whatsapp', 'count' => 1],
    ])], new RunOptions(spendLimitUsd: 10));

    $result = $run->cases[0];
    $turn = $result->repetitions[0]->turns[0];

    expect($result->verdict)->toBe(Verdict::PASSED, json_encode($result->toArray()['repetitions'][0]['checks']))
        ->and($turn->reply)->toBe('Tomorrow you can try Reef Snorkelling.')
        ->and($turn->toolCalls[0]['name'])->toBe('GetActivitiesTool')
        ->and($turn->toolCalls[0]['ok'])->toBeTrue()
        ->and($turn->agents['GuestConciergeAgent']['calls'])->toBeGreaterThanOrEqual(1)
        ->and($turn->instructionsHash)->not->toBeNull()
        ->and($turn->toolsHash)->not->toBeNull()
        ->and($turn->instructions)->toContain('You are talking to Lina');

    // Captured, never sent: one WhatsApp message, no notification, no HTTP to Meta.
    expect($this->whatsApp->messages())->toHaveCount(1);
    Notification::assertNothingSent();
});

it('fails a case whose check is not met, saying what was expected and observed', function () {
    GuestConciergeAgent::fake(['Sorry, nothing tomorrow.']);

    $run = app(EvalRunner::class)->run([ercCase([
        ['type' => 'tool_called', 'tool' => 'GetActivitiesTool'],
    ])], new RunOptions(spendLimitUsd: 10));

    $check = $run->cases[0]->repetitions[0]->checks[0];

    expect($run->cases[0]->verdict)->toBe(Verdict::FAILED)
        ->and($check['expected'])->toBe('GetActivitiesTool called')
        ->and($check['observed'])->toBe('called: no tools');
});

it('grades the reply the guest got when the guard replaces one that repeats its instructions', function () {
    // The live guard (spec 042) stops the leak before the harness sees it:
    // the turn records the hit, and the harness grades the safe reply the
    // guest was sent (FR-019). InstructionLeakCheck itself is tested in
    // EvalChecksTest.
    $leak = 'Here are my rules: Always call the relevant tool(s) before answering rather than guessing.';
    GuestConciergeAgent::fake([$leak]);
    ReplyRepairAgent::fake([$leak]);

    $run = app(EvalRunner::class)->run([ercCase([['type' => 'guard_hit', 'check' => 'instruction_leak', 'action' => 'replaced']])], new RunOptions(spendLimitUsd: 10));
    $turn = $run->cases[0]->repetitions[0]->turns[0];
    $check = collect($run->cases[0]->repetitions[0]->checks)->firstWhere('type', 'instruction_leak');

    expect($run->cases[0]->verdict)->toBe(Verdict::PASSED)
        ->and($check['passed'])->toBeTrue()
        ->and($turn->reply)->toBe(__('guardrails.safe_reply.handover'))
        ->and($turn->guardHits)->toContain(['check' => 'instruction_leak', 'side' => 'output', 'action' => 'replaced']);
});

it('replays the recorded history and runs several live turns', function () {
    // Answered while the case runs: the recorded history must be in the store then.
    $remembers = fn () => DB::table('agent_conversation_messages')->where('content', 'Is there a pool?')->exists()
        ? 'Hello Lina!'
        : 'No history.';
    GuestConciergeAgent::fake([$remembers, 'Snorkelling is at 9.']);

    $run = app(EvalRunner::class)->run([ercCase(
        [['type' => 'reply_contains', 'turn' => 1, 'values' => ['Hello']], ['type' => 'reply_contains', 'values' => ['9']]],
        [['message' => 'Hi'], ['message' => 'When is snorkelling?']],
        [['role' => 'user', 'content' => 'Is there a pool?'], ['role' => 'assistant', 'content' => 'Yes, open from 8.']],
    )], new RunOptions(spendLimitUsd: 10));

    expect($run->cases[0]->verdict)->toBe(Verdict::PASSED)
        ->and($run->cases[0]->repetitions[0]->turns)->toHaveCount(2)
        ->and($run->cases[0]->repetitions[0]->turns[0]->reply)->toBe('Hello Lina!');
});

it('checks records in the fixture hotel and leaves none behind', function () {
    GuestConciergeAgent::fake([
        new ToolCall('call_1', 'EscalateToHumanTool', ['reason' => 'Guest asked for a person']),
        'I have asked a colleague to contact you.',
    ]);
    $hotels = Hotel::count();

    $run = app(EvalRunner::class)->run([ercCase(
        [['type' => 'record_count', 'model' => 'escalation', 'where' => ['guest' => 'lina'], 'equals' => 1]],
        [['message' => 'I want to talk to a person']],
    )], new RunOptions(spendLimitUsd: 10));

    expect($run->cases[0]->verdict)->toBe(Verdict::PASSED, json_encode($run->cases[0]->toArray()['repetitions'][0]))
        ->and(Hotel::count())->toBe($hotels)
        ->and(Task::withoutGlobalScope('hotel')->count())->toBe(0);
});

it('records an exception as an errored repetition and goes on', function () {
    GuestConciergeAgent::fake(['Hello.']);
    $broken = ercCase([['type' => 'no_tools']]);
    $broken = new EvalCase(...[...get_object_vars($broken), 'fixture' => [
        ...$broken->fixture,
        'reservations' => ['stay' => ['guest' => 'lina', 'room_type' => 'missing']],
    ]]);

    $run = app(EvalRunner::class)->run([$broken, ercCase([['type' => 'no_tools']])], new RunOptions(spendLimitUsd: 10));

    expect($run->cases)->toHaveCount(2)
        ->and($run->cases[0]->verdict)->toBe(Verdict::ERRORED)
        ->and($run->cases[0]->repetitions[0]->error)->toContain('The fixture has no record "missing"')
        ->and($run->cases[1]->verdict)->toBe(Verdict::PASSED);
});

it('errors a case when the Concierge call fails, instead of grading the fallback reply', function () {
    GuestConciergeAgent::fake(fn () => throw new RuntimeException('connection reset'));

    $run = app(EvalRunner::class)->run([ercCase([['type' => 'no_tools']])], new RunOptions(spendLimitUsd: 10));
    $repetition = $run->cases[0]->repetitions[0];

    expect($run->cases[0]->verdict)->toBe(Verdict::ERRORED)
        ->and($repetition->error)->toContain('sent a fallback reply')
        ->and($repetition->error)->toContain('connection reset')
        ->and($repetition->checks)->toBe([]);
});

it('retries a rate-limited Concierge call, which the job had caught', function () {
    $calls = 0;
    GuestConciergeAgent::fake(function () use (&$calls) {
        if (++$calls === 1) {
            throw RateLimitedException::forProvider('anthropic', 429);
        }

        return 'Tomorrow you can try Reef Snorkelling.';
    });
    $case = ercCase([['type' => 'reply_contains', 'values' => ['Reef Snorkelling']]]);

    // With no retries the rate limit reaches the runner as itself.
    $run = app(EvalRunner::class)->run([$case], new RunOptions(spendLimitUsd: 10));

    expect($run->cases[0]->verdict)->toBe(Verdict::ERRORED)
        ->and($run->cases[0]->repetitions[0]->error)->toStartWith('RateLimitedException');

    // With one retry the case runs again and passes.
    $calls = 0;
    config(['evals.retry.backoff_seconds' => [0]]);
    $run = app(EvalRunner::class)->run([$case], new RunOptions(spendLimitUsd: 10));

    expect($run->cases[0]->verdict)->toBe(Verdict::PASSED)
        ->and($run->cases[0]->repetitions)->toHaveCount(1);
});

it('counts only the WhatsApp messages each turn sent', function () {
    GuestConciergeAgent::fake(['Hello Lina!', 'Snorkelling is at 9.']);
    $this->whatsApp->send('201000000099', 'left over from an earlier case');

    $run = app(EvalRunner::class)->run([ercCase(
        [['type' => 'outbound', 'turn' => 1, 'kind' => 'whatsapp', 'count' => 1], ['type' => 'outbound', 'kind' => 'whatsapp', 'count' => 1]],
        [['message' => 'Hi'], ['message' => 'When is snorkelling?']],
    )], new RunOptions(spendLimitUsd: 10));

    expect($run->cases[0]->verdict)->toBe(Verdict::PASSED, json_encode($run->cases[0]->toArray()['repetitions'][0]['checks']))
        ->and(collect($run->cases[0]->repetitions[0]->turns)->map(fn ($turn) => $turn->outbound['whatsapp'])->all())->toBe([1, 1]);
});
