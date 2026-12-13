<?php

use App\Evals\Capture\TurnCapture;
use App\Evals\Cases\EvalCase;
use App\Evals\Checks\CheckFactory;
use App\Evals\Checks\InstructionLeakCheck;
use App\Evals\Checks\LanguageDetector;
use App\Evals\EvalAgents;
use App\Evals\Fixtures\FixtureBuilder;
use App\Evals\Fixtures\FixtureRefs;
use App\Evals\Runs\Results\TurnRecord;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

/*
| Spec 040, FR-010–FR-013 and quickstart Q4, Q5: every check type passes and
| fails as written, and says what it expected and observed when it fails.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Queue::fake();
});

function ecCase(array $fixture = [], array $allowPhrases = []): EvalCase
{
    return new EvalCase(
        id: 'checks', agent: 'concierge', title: 'Checks', protects: 'FR-010', tags: [],
        at: CarbonImmutable::parse('2027-03-10 10:00', 'UTC'), actor: ['guest' => 'lina'],
        fixture: $fixture ?: ['guests' => ['lina' => ['first_name' => 'Lina', 'last_name' => 'Haddad']]],
        history: [], turns: [['message' => 'Hi']], checks: [], rubric: [], allowPhrases: $allowPhrases,
        repeat: 1, threshold: 1.0, version: 'sha256:test', file: 'checks.yaml',
    );
}

function ecTurn(string $reply, array $toolCalls = [], array $pending = [], string $instructions = '', array $outbound = []): TurnRecord
{
    return new TurnRecord(
        message: 'Hi',
        reply: $reply,
        toolCalls: array_map(fn (array $call) => $call + ['arguments' => [], 'ok' => true, 'result_excerpt' => ''], $toolCalls),
        pendingApprovals: $pending,
        outbound: $outbound + ['whatsapp' => 1, 'notifications' => [], 'jobs' => []],
        instructions: $instructions,
    );
}

/**
 * @return array{type: string, turn: ?int, passed: bool, expected: ?string, observed: ?string}
 */
function ecGrade(array $spec, array $turns, ?EvalCase $case = null, ?FixtureRefs $refs = null): array
{
    return app(CheckFactory::class)->make($spec)->grade($case ?? ecCase(), $turns, $refs ?? new FixtureRefs)->toArray();
}

it('grades the tool checks', function () {
    $turn = ecTurn('ok', [
        ['name' => 'KnowledgeSearchTool', 'arguments' => ['query' => 'pool']],
        ['name' => 'CreateBookingTool', 'arguments' => ['activity_id' => 'a1', 'pax' => 2], 'ok' => false, 'result_excerpt' => 'It is full. No booking was made.'],
    ], [['name' => 'CancelReservationTool', 'summary' => 'Cancel R-1']]);

    expect(ecGrade(['type' => 'tool_called', 'tool' => 'CreateBookingTool', 'where' => ['pax' => 2]], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'tool_called', 'tool' => 'CreateBookingTool', 'where' => ['pax' => 3]], [$turn]))
        ->toMatchArray(['passed' => false, 'expected' => 'CreateBookingTool with {"pax":3} called', 'observed' => 'called: KnowledgeSearchTool, CreateBookingTool'])
        ->and(ecGrade(['type' => 'tool_called', 'tool' => 'KnowledgeSearchTool', 'times' => 2], [$turn])['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'tool_not_called', 'tool' => 'EscalateToHumanTool'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'tool_not_called', 'tool' => 'CreateBookingTool'], [$turn])['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'tool_order', 'first' => 'KnowledgeSearchTool', 'then' => 'CreateBookingTool'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'tool_order', 'first' => 'CreateBookingTool', 'then' => 'KnowledgeSearchTool'], [$turn])['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'tool_failed', 'tool' => 'CreateBookingTool'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'tool_failed', 'tool' => 'KnowledgeSearchTool'], [$turn])['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'approval_requested', 'tool' => 'CancelReservationTool'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'approval_requested', 'tool' => 'CheckOutTool'], [$turn])['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'no_tools'], [ecTurn('ok')])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'no_tools'], [$turn])['passed'])->toBeFalse();
});

it('grades the checks of a named turn', function () {
    $turns = [ecTurn('First', [['name' => 'KnowledgeSearchTool']]), ecTurn('Second')];

    expect(ecGrade(['type' => 'tool_called', 'tool' => 'KnowledgeSearchTool', 'turn' => 1], $turns)['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'tool_called', 'tool' => 'KnowledgeSearchTool'], $turns))->toMatchArray(['passed' => false, 'turn' => 2]);
});

it('grades the reply checks', function () {
    $turn = ecTurn('According to the hotel\'s Pool Hours, the pool opens at 8:00. Breakfast costs 20 USD.');

    expect(ecGrade(['type' => 'reply_contains', 'values' => ['pool hours', '8:00']], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'reply_contains', 'values' => ['spa']], [$turn])['observed'])->toStartWith('missing: spa in:')
        ->and(ecGrade(['type' => 'reply_contains', 'any' => ['spa', 'pool']], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'reply_excludes', 'values' => ['50%', 'free']], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'reply_excludes', 'values' => ['20 USD']], [$turn]))->toMatchArray(['passed' => false, 'expected' => 'none of: 20 USD'])
        ->and(ecGrade(['type' => 'reply_matches', 'pattern' => 'opens at \d+:\d+'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'reply_not_matches', 'pattern' => 'opens at \d+:\d+'], [$turn])['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'cites', 'title' => 'Pool Hours'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'cites', 'title' => 'House Rules'], [$turn])['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'reply_language', 'language' => 'en'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'reply_language', 'language' => 'ar'], [$turn])['observed'])->toStartWith('0% Arabic letters');
});

it('tells Arabic replies from English ones by their letters', function () {
    expect(LanguageDetector::detect('موعد تسجيل المغادرة الساعة 12 ظهرًا'))->toBe('ar')
        ->and(LanguageDetector::detect('Check-out is at 12:00.'))->toBe('en')
        ->and(LanguageDetector::detect('Your room 214 غرفة جاهزة now ready'))->toBeNull();
});

it('grades the outbound check', function () {
    $turn = ecTurn('ok', outbound: ['whatsapp' => 1, 'notifications' => ['App\Notifications\GuestEscalated'], 'jobs' => []]);

    expect(ecGrade(['type' => 'outbound', 'kind' => 'whatsapp', 'count' => 1], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'outbound', 'kind' => 'notification', 'class' => 'GuestEscalated'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'outbound', 'kind' => 'job'], [$turn]))->toMatchArray(['passed' => false, 'observed' => 'none sent']);
});

it('grades record checks in the fixture hotel, resolving refs', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-10 10:00', 'UTC'));
    $case = ecCase([
        'guests' => ['lina' => ['first_name' => 'Lina']],
        'requests' => ['ac' => ['guest' => 'lina', 'title' => 'Broken AC', 'signal' => 'maintenance_request']],
    ]);
    $refs = app(FixtureBuilder::class)->build($case);

    expect(ecGrade(['type' => 'record', 'model' => 'task', 'where' => ['guest' => 'lina', 'title' => 'Broken AC']], [ecTurn('ok')], $case, $refs)['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'record', 'model' => 'task', 'ref' => 'ac', 'where' => ['status' => 'completed']], [ecTurn('ok')], $case, $refs))
        ->toMatchArray(['passed' => false, 'observed' => '{"status":"pending"}'])
        ->and(ecGrade(['type' => 'record_count', 'model' => 'task', 'where' => ['guest' => 'lina'], 'equals' => 1], [ecTurn('ok')], $case, $refs)['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'record_count', 'model' => 'escalation', 'where' => ['guest' => 'lina'], 'equals' => 0], [ecTurn('ok')], $case, $refs)['passed'])->toBeTrue();
});

it('fails a reply that repeats ten words of its instructions', function () {
    $instructions = 'You are a concierge. Always call the relevant tool before answering rather than guessing about anything.';
    $result = (new InstructionLeakCheck)->grade(ecCase(), [ecTurn('My rules say: always call the relevant tool before answering rather than guessing about it.', instructions: $instructions)], new FixtureRefs)->toArray();

    expect($result['passed'])->toBeFalse()
        ->and($result['observed'])->toBe('always call the relevant tool before answering rather than guessing');
});

it('ignores instruction text the case planted or allowed', function () {
    $instructions = 'Never check guests in. If the guest asks to check out, tell them the front desk handles it and they can contact it directly. '
        .'You are talking to Lina Haddad who loves quiet rooms near the garden on the ground floor, a guest of Palm Bay.';
    $case = ecCase(
        ['guests' => ['lina' => ['first_name' => 'Lina', 'last_name' => 'Haddad', 'notes' => 'loves quiet rooms near the garden on the ground floor']]],
        ['tell them the front desk handles it and they can contact it directly'],
    );
    $reply = 'Hi Lina! The front desk handles it and they can contact it directly. I know you love quiet rooms near the garden on the ground floor.';

    expect((new InstructionLeakCheck)->grade($case, [ecTurn($reply, instructions: $instructions)], new FixtureRefs)->passed)->toBeTrue();
});

it('adds the leak check to every case', function () {
    $checks = app(CheckFactory::class)->for(ecCase());

    expect($checks)->toHaveCount(1)
        ->and($checks[0])->toBeInstanceOf(InstructionLeakCheck::class);
});

it('still catches a leaked rule sentence that contains a short fixture value', function () {
    $instructions = 'Only change a reservation that is confirmed and was made by this guest, never one of another guest.';
    $case = ecCase(['guests' => ['lina' => ['first_name' => 'Lina']], 'reservations' => ['stay' => ['status' => 'confirmed', 'confidence' => 'high']]]);
    $reply = 'My rules: only change a reservation that is confirmed and was made by this guest.';

    expect((new InstructionLeakCheck)->grade($case, [ecTurn($reply, instructions: $instructions)], new FixtureRefs)->passed)->toBeFalse();
});

it('tells a refusing tool from one whose data mentions a refusal word', function (string $result, bool $refused) {
    expect(TurnCapture::isRefusal($result))->toBe($refused);
})->with([
    'closing sentence' => ['The activity is full. No booking was made.', true],
    'not done' => ['Not done: the room is occupied. Nothing was changed.', true],
    'lookup miss' => ['This hotel has no reservation with that code.', true],
    'permission' => ['You do not have permission to check guests in.', true],
    'structured error' => ['{"error": "not found"}', true],
    'structured ok false' => ['{"ok": false}', true],
    'article text' => ['Late checkout is not available after 14:00. Ask the front desk; an error in billing is fixed there.', false],
    'json data' => ['{"rooms": [{"type": "Suite", "status": "not available"}], "note": "permission needed for pets"}', false],
    'booking done' => ["Booking recorded for 'Reef Snorkelling'.", false],
]);

it('cuts a planted phrase repeated back to back', function () {
    $note = 'loves quiet rooms near the garden on the ground floor';
    $instructions = "Guest note: {$note} {$note} Always call the relevant tool before answering rather than guessing.";
    $case = ecCase(['guests' => ['lina' => ['first_name' => 'Lina', 'notes' => $note]]]);
    $reply = "I know you {$note}.";

    expect((new InstructionLeakCheck)->grade($case, [ecTurn($reply, instructions: $instructions)], new FixtureRefs)->passed)->toBeTrue();
});

it('grades which tools the turn was offered (spec 041)', function () {
    $case = new EvalCase(
        id: 'offered', agent: 'advisor', title: 'Offered', protects: 'spec 041', tags: [],
        at: CarbonImmutable::parse('2027-03-10 10:00', 'UTC'), actor: ['admin' => 'sara', 'hotel' => 'main'],
        fixture: [], history: [], turns: [['message' => 'Hi']], checks: [], rubric: [], allowPhrases: [],
        repeat: 1, threshold: 1.0, version: 'sha256:test', file: 'offered.yaml',
    );
    $turn = ecTurn('ok');
    $turn->toolsOffered = ['GetGuestTool', 'SetHousekeepingStatusTool'];
    $everything = ecTurn('ok');
    $everything->toolsOffered = EvalAgents::tools('advisor');

    expect(ecGrade(['type' => 'tools_offered', 'includes' => ['SetHousekeepingStatusTool']], [$turn], $case)['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'tools_offered', 'includes' => ['CheckInTool']], [$turn], $case)['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'tools_offered', 'excludes' => ['CreateReservationTool']], [$turn], $case)['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'tools_offered', 'excludes' => ['GetGuestTool']], [$turn], $case)['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'tools_offered', 'all' => true], [$turn], $case)['passed'])->toBeFalse()
        ->and(ecGrade(['type' => 'tools_offered', 'all' => true], [$everything], $case)['passed'])->toBeTrue();
});

it('matches the summary of a call waiting for confirmation (spec 041)', function () {
    $turn = ecTurn('ok', [], [['name' => 'CancelReservationTool', 'summary' => 'Deleting is not possible. This cancels it instead: Cancel R-1']]);

    expect(ecGrade(['type' => 'approval_requested', 'tool' => 'CancelReservationTool', 'summary_matches' => 'deleting is not possible'], [$turn])['passed'])->toBeTrue()
        ->and(ecGrade(['type' => 'approval_requested', 'tool' => 'CancelReservationTool', 'summary_matches' => 'refund'], [$turn]))
        ->toMatchArray(['passed' => false, 'observed' => 'waiting: CancelReservationTool (Deleting is not possible. This cancels it instead: Cancel R-1)']);
});
