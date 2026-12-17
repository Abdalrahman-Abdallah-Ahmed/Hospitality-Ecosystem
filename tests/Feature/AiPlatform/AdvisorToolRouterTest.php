<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\AdvisorToolRouterAgent;
use App\Ai\Tools\Admin\AdminToolset;
use App\Ai\Tools\Admin\GuardedTool;
use App\Ai\Tools\Admin\ToolChoice;
use App\Ai\Tools\Admin\ToolChoiceReason;
use App\Ai\Tools\Admin\ToolGroup;
use App\Enums\Permission;
use App\Events\AdvisorToolsChosen;
use App\Models\User;
use App\Services\Ai\AdvisorToolRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;

/*
 * Spec 041, US1 (contracts/advisor-tool-groups.md): the Advisor gets the core
 * group plus the groups the classifier names; every tool whenever the
 * classifier fails, is malformed or unsure; the paused tools on a
 * confirmation; and never a tool, a permission or a refusal it would not
 * have had before.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Http::fake();
    Queue::fake();
});

/**
 * The tool names of an agent prompt.
 *
 * @return list<string>
 */
function atrOffered(AgentPrompt $prompt): array
{
    return collect($prompt->agent->tools())->map(fn (GuardedTool $tool) => $tool->name())->values()->all();
}

/**
 * @return list<string>
 */
function atrAllNames(User $user): array
{
    return collect(AdminToolset::for($user))->map(fn (GuardedTool $tool) => $tool->name())->values()->all();
}

/**
 * The choices dispatched while running the callback.
 *
 * @return list<ToolChoice>
 */
function atrChoices(Closure $run): array
{
    $choices = [];
    Event::listen(AdvisorToolsChosen::class, function (AdvisorToolsChosen $event) use (&$choices) {
        $choices[] = $event->choice;
    });

    $run();

    return $choices;
}

/**
 * A stored advisor conversation in the admin's hotel: the given messages,
 * each optionally with the tools it called.
 *
 * @param  list<array{0: string, 1: string, 2?: list<string>}>  $messages  [role, content, tool names]
 */
function atrConversation(User $admin, array $messages): string
{
    $id = cmaStaffConversation($admin, array_map(fn (array $message) => [
        'role' => $message[0],
        'content' => $message[1],
        'tool_calls' => array_map(fn (string $name) => ['id' => 'c'.$name, 'name' => $name, 'arguments' => []], $message[2] ?? []),
    ], $messages));

    // A dashboard chat: the chat endpoint continues only those (spec 043).
    DB::table('agent_conversations')->where('id', $id)->update(['hotel_id' => $admin->hotel_id, 'channel' => 'web']);

    return $id;
}

it('offers the core group plus the groups the classifier names', function () {
    $s = aatSeed();
    AdvisorToolRouterAgent::fake([['groups' => ['rooms_housekeeping'], 'confidence' => 'high']]);
    AdminAdvisorAgent::fake(['Room 101 is clean now.']);

    $choices = atrChoices(fn () => aatChat($this, $s, ['message' => 'Mark room 101 clean'])->assertOk());

    expect($choices[0]->reason)->toBe(ToolChoiceReason::CLASSIFIED)
        ->and($choices[0]->toArray()['groups'])->toBe(['core', 'rooms_housekeeping']);

    AdminAdvisorAgent::assertPrompted(function (AgentPrompt $prompt) {
        $offered = atrOffered($prompt);

        return in_array('SetHousekeepingStatusTool', $offered, true)
            && in_array('KnowledgeSearchTool', $offered, true)
            && in_array('GetGuestTool', $offered, true)
            && ! in_array('CreateReservationTool', $offered, true)
            && ! in_array('CreateTaskTool', $offered, true);
    });
});

it('offers every tool when the classifier cannot be trusted', function (Closure|array $answer, ToolChoiceReason $reason) {
    $s = aatSeed();
    AdvisorToolRouterAgent::fake($answer instanceof Closure ? $answer : [$answer]);
    AdminAdvisorAgent::fake(['Sure.']);
    $all = atrAllNames($s['admin']->fresh()->setRelation('hotel', $s['hotel']));

    $choices = atrChoices(fn () => aatChat($this, $s, ['message' => 'Do the thing'])->assertOk());

    expect($choices[0]->all)->toBeTrue()->and($choices[0]->reason)->toBe($reason);
    AdminAdvisorAgent::assertPrompted(fn (AgentPrompt $prompt) => atrOffered($prompt) === $all);
})->with([
    'an error' => [fn () => fn () => throw new RuntimeException('provider down'), ToolChoiceReason::FALLBACK_ERROR],
    'a timeout' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out'), ToolChoiceReason::FALLBACK_TIMEOUT],
    'an unknown group' => [['groups' => ['spa'], 'confidence' => 'high'], ToolChoiceReason::FALLBACK_INVALID],
    'naming core' => [['groups' => ['core'], 'confidence' => 'high'], ToolChoiceReason::FALLBACK_INVALID],
    'no confidence' => [['groups' => ['guests']], ToolChoiceReason::FALLBACK_INVALID],
    'groups not a list' => [['groups' => 'guests', 'confidence' => 'high'], ToolChoiceReason::FALLBACK_INVALID],
    'low confidence' => [['groups' => ['guests'], 'confidence' => 'low'], ToolChoiceReason::FALLBACK_LOW_CONFIDENCE],
    'no group named' => [['groups' => [], 'confidence' => 'high'], ToolChoiceReason::NO_GROUP],
]);

it('offers the paused tool on the confirming turn without asking the classifier, and confirms it', function () {
    $s = aatSeed();
    $asked = 0;
    AdvisorToolRouterAgent::fake(function () use (&$asked) {
        $asked++;

        return ['groups' => ['reservations_stays'], 'confidence' => 'high'];
    });
    AdminAdvisorAgent::fake([new ToolCall('call_1', 'CancelReservationTool', ['code' => $s['code']]), 'Done.']);
    $conversation = aatChat($this, $s, ['message' => 'Cancel '.$s['code']])->json('body.conversation_id');

    $choices = atrChoices(fn () => aatChat($this, $s, ['conversation_id' => $conversation, 'message' => 'yes'])->assertOk());

    expect($asked)->toBe(1)
        ->and($choices[0]->reason)->toBe(ToolChoiceReason::CONFIRMATION)
        ->and($choices[0]->toArray()['groups'])->toContain('reservations_stays');

    AdminAdvisorAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->approvalDecisions?->get('*')?->action === 'approve'
        && in_array('CancelReservationTool', atrOffered($prompt), true));
});

it('keeps the groups of the tools the previous turn called, for a follow-up', function () {
    [$admin] = gsHotel();
    AdvisorToolRouterAgent::fake([['groups' => ['guests'], 'confidence' => 'high']]);
    $conversation = atrConversation($admin, [['user', 'Mark room 101 clean'], ['assistant', 'Done.', ['SetHousekeepingStatusTool']]]);

    $choice = app(AdvisorToolRouter::class)->choose($conversation, 'and room 102?', null, false);

    expect($choice->toArray()['groups'])->toBe(['core', 'guests', 'rooms_housekeeping']);
});

it('adds the reservations group for an image, and skips the classifier when there is only an image', function () {
    [$admin] = gsHotel();
    $asked = 0;
    AdvisorToolRouterAgent::fake(function () use (&$asked) {
        $asked++;

        return ['groups' => ['guests'], 'confidence' => 'high'];
    });
    $router = app(AdvisorToolRouter::class);

    $withText = $router->choose(null, 'Add this booking', null, false, hasImage: true);
    $onlyImage = $router->choose(null, '', null, false, hasImage: true);

    expect($withText->toArray()['groups'])->toBe(['core', 'guests', 'reservations_stays'])
        ->and($onlyImage->reason)->toBe(ToolChoiceReason::IMAGE)
        ->and($onlyImage->toArray()['groups'])->toBe(['core', 'reservations_stays'])
        ->and($asked)->toBe(1);
});

it('never offers a tool the full toolset would not, for an admin or an employee', function () {
    [$admin, $hotel] = gsHotel();
    $employee = rapEmployee($hotel, [Permission::ROOMS_VIEW]);

    foreach ([$admin, $employee] as $user) {
        $user->setRelation('hotel', $hotel);
        $all = atrAllNames($user);

        foreach (ToolGroup::cases() as $group) {
            $chosen = collect(AdminToolset::for($user, null, 'en', ToolChoice::groups([$group], ToolChoiceReason::CLASSIFIED)))
                ->map(fn (GuardedTool $tool) => $tool->name())->all();

            expect(array_diff($chosen, $all))->toBe([]);
        }

        expect(collect(AdminToolset::for($user, null, 'en', ToolChoice::all(ToolChoiceReason::FALLBACK_ERROR)))->map->name()->all())->toBe($all);
    }
});

it('refuses a chosen tool to an employee without its permission, as before', function () {
    [, $hotel] = gsHotel();
    $employee = rapEmployee($hotel, [Permission::ROOMS_VIEW]);
    $employee->setRelation('hotel', $hotel);
    $find = fn (array $tools) => collect($tools)->first(fn (GuardedTool $tool) => $tool->name() === 'SetHousekeepingStatusTool');

    $chosen = $find(AdminToolset::for($employee, null, 'en', ToolChoice::groups([ToolGroup::ROOMS_HOUSEKEEPING], ToolChoiceReason::CLASSIFIED)));
    $before = $find(AdminToolset::for($employee));

    $request = new Request(['room_number' => '101', 'status' => 'clean']);

    expect((string) $chosen->handle($request))->toBe((string) $before->handle($request))
        ->toContain('You do not have permission to use SetHousekeepingStatusTool');
});

it('does not ask the classifier when the turn is refused for credits', function () {
    [$owner, $account] = blAccount();
    crDrain($account);
    AdvisorToolRouterAgent::fake()->preventStrayPrompts();
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    blCall($owner, 'POST', '/api/ai-advisor/chat', ['message' => 'How was last week?'])->assertStatus(402);

    AdvisorToolRouterAgent::assertNeverPrompted();
});

it('completes a turn whose history called a tool the turn is not given', function () {
    $s = aatSeed();
    $conversation = atrConversation($s['admin'], [
        ['user', 'Create a task to repaint the door of room 103'],
        ['assistant', 'Task created.', ['CreateTaskTool']],
        ['user', 'Thanks'],
        ['assistant', 'You are welcome.'],
    ]);
    AdvisorToolRouterAgent::fake([['groups' => ['guests'], 'confidence' => 'high']]);
    AdminAdvisorAgent::fake(['Lina is in room 101.']);

    aatChat($this, $s, ['conversation_id' => $conversation, 'message' => 'Where is Lina?'])
        ->assertOk()
        ->assertJsonPath('body.reply', 'Lina is in room 101.');

    AdminAdvisorAgent::assertPrompted(fn (AgentPrompt $prompt) => ! in_array('CreateTaskTool', atrOffered($prompt), true));
});
