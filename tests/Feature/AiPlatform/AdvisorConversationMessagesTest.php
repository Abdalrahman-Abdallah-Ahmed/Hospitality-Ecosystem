<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Enums\UserRole;
use App\Exceptions\AiSpendCeilingExceededException;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\User;
use App\Services\AiCost\AiSpendCeiling;
use App\Services\Billing\Subscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\ToolResult;

/*
| Spec 043, User Story 4: opening an advisor conversation returns what was said
| in it, newest page first, and the actions still waiting for confirmation.
| Nothing about tools, cost or other conversations is ever returned.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Embeddings::fake();
});

const ACM_START = '2026-12-15 08:00:00';

function acmConversation(User $admin, array $overrides = []): string
{
    $id = (string) Str::uuid7();

    DB::table('agent_conversations')->insert(array_merge([
        'id' => $id,
        'participant_type' => Conversation::participantType($admin),
        'participant_id' => $admin->id,
        'hotel_id' => $admin->hotel_id,
        'channel' => 'web',
        'title' => 'Cancel BK-1042',
        'created_at' => ACM_START,
        'updated_at' => ACM_START,
        'deleted_at' => null,
    ], $overrides));

    return $id;
}

/**
 * One stored row, as an array. `$order` makes its id (a time-ordered UUID) later
 * than every row with a smaller number, a millisecond apart, whatever the clock
 * says.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function acmRow(string $conversationId, User $admin, string $role, string $content, int $order, array $overrides = []): array
{
    $at = CarbonImmutable::parse(ACM_START)->addSeconds($order);

    return array_merge([
        'id' => (string) Str::uuid7($at),
        'conversation_id' => $conversationId,
        'participant_type' => Conversation::participantType($admin),
        'participant_id' => $admin->id,
        'agent' => AdminAdvisorAgent::class,
        'role' => $role,
        'content' => $content,
        'attachments' => '[]',
        'tool_calls' => '[]',
        'tool_results' => '[]',
        'usage' => '[]',
        'meta' => '[]',
        'approval_state' => null,
        'created_at' => $at,
        'updated_at' => $at,
    ], $overrides);
}

/** @param  array<string, mixed>  $overrides */
function acmMessage(string $conversationId, User $admin, string $role, string $content, int $order, array $overrides = []): string
{
    $row = acmRow($conversationId, $admin, $role, $content, $order, $overrides);
    DB::table('agent_conversation_messages')->insert($row);

    return $row['id'];
}

/** A conversation of `$count` messages, "Message 1" to "Message N", the admin and the advisor taking turns. */
function acmThread(User $admin, int $count): string
{
    $conversation = acmConversation($admin);

    foreach (range(1, $count) as $i) {
        acmMessage($conversation, $admin, $i % 2 === 1 ? 'user' : 'assistant', "Message {$i}", $i);
    }

    return $conversation;
}

function acmOpen(User $user, string $id, string $query = '')
{
    return test()->withHeaders(apiHeaders())->actingAs($user, 'sanctum')->getJson("/api/ai-advisor/conversations/{$id}{$query}");
}

/** @return list<string> */
function acmTexts($response): array
{
    return collect($response->json('body.messages'))->pluck('text')->all();
}

/** The last message of an opened conversation. */
function acmLast($response): array
{
    return collect($response->json('body.messages'))->last();
}

it('rejects an unauthenticated request', function () {
    $this->withHeaders(apiHeaders())->getJson('/api/ai-advisor/conversations/'.Str::uuid7())->assertStatus(401);
});

it('returns the admin and advisor messages in reading order and nothing about tools', function () {
    [$admin] = adminWithHotel();
    $id = acmConversation($admin);
    acmMessage($id, $admin, 'user', 'How busy are we?', 1);
    acmMessage($id, $admin, 'assistant', '', 2, ['tool_calls' => json_encode([['id' => 'c1', 'name' => 'GetReportTool', 'arguments' => ['report' => 'SECRET-ARGUMENT']]])]);
    acmMessage($id, $admin, 'assistant', 'Occupancy is 40%.', 3, ['tool_results' => json_encode([['id' => 'c1', 'name' => 'GetReportTool', 'arguments' => [], 'result' => 'SECRET-RESULT']]), 'usage' => json_encode(['input_tokens' => 99])]);
    acmMessage($id, $admin, 'user', 'And tomorrow?', 4);
    acmMessage($id, $admin, 'assistant', 'Tomorrow is 55%.', 5);

    $response = acmOpen($admin, $id)->assertOk()
        ->assertJsonPath('message', 'Advisor conversation fetched successfully.')
        ->assertJsonPath('body.conversation.id', $id)
        ->assertJsonPath('body.conversation.title', 'Cancel BK-1042')
        ->assertJsonPath('body.has_older', false)
        ->assertJsonPath('body.pending_confirmation', null);

    expect(acmTexts($response))->toBe(['How busy are we?', 'Occupancy is 40%.', 'And tomorrow?', 'Tomorrow is 55%.'])
        ->and(collect($response->json('body.messages'))->pluck('sender')->all())->toBe(['admin', 'advisor', 'admin', 'advisor'])
        ->and(array_keys($response->json('body.messages.0')))->toBe(['id', 'sender', 'text', 'sent_at'])
        ->and(array_keys($response->json('body.conversation')))->toBe(['id', 'title', 'created_at', 'last_active_at'])
        ->and($response->getContent())->not->toContain('GetReportTool')->not->toContain('SECRET')->not->toContain('input_tokens');
});

it('answers an empty list for a conversation with nothing readable', function () {
    [$admin] = adminWithHotel();
    $id = acmConversation($admin);

    acmOpen($admin, $id)->assertOk()->assertJsonPath('body.messages', [])->assertJsonPath('body.has_older', false);
});

it('opens at the latest messages and pages back with before, none repeated or missing', function () {
    [$admin] = adminWithHotel();
    $id = acmThread($admin, 120);

    $before = '';

    foreach ([[range(71, 120), true], [range(21, 70), true], [range(1, 20), false]] as [$numbers, $hasOlder]) {
        $page = acmOpen($admin, $id, "?per_page=50{$before}")->assertOk();

        expect(acmTexts($page))->toBe(array_map(fn (int $i) => "Message {$i}", $numbers))
            ->and($page->json('body.has_older'))->toBe($hasOlder);

        $before = '&before='.$page->json('body.messages.0.id');
    }
});

it('keeps the older pages the same when a message arrives while the admin pages back', function () {
    [$admin] = adminWithHotel();
    $id = acmThread($admin, 120);

    $first = acmOpen($admin, $id, '?per_page=50')->assertOk();
    acmMessage($id, $admin, 'user', 'Message 121', 121);

    $second = acmOpen($admin, $id, '?per_page=50&before='.$first->json('body.messages.0.id'))->assertOk();

    expect(acmTexts($second))->toBe(array_map(fn (int $i) => "Message {$i}", range(21, 70)));
});

it('keeps two messages stored in the same second in the order they were stored', function () {
    [$admin] = adminWithHotel();
    $id = acmConversation($admin);
    $same = CarbonImmutable::parse(ACM_START)->addMinute();
    acmMessage($id, $admin, 'user', 'Cancel it', 2, ['created_at' => $same, 'updated_at' => $same]);
    acmMessage($id, $admin, 'assistant', 'Done.', 3, ['created_at' => $same, 'updated_at' => $same]);

    expect(acmTexts(acmOpen($admin, $id)->assertOk()))->toBe(['Cancel it', 'Done.']);
});

it('shows a confirmation question and hides what the admin never saw', function () {
    [$admin] = adminWithHotel();
    $id = acmConversation($admin);
    $paused = json_encode(['pending' => ['call_1' => 'Cancel reservation BK-1.']]);
    acmMessage($id, $admin, 'user', 'Cancel BK-1', 1);
    acmMessage($id, $admin, 'assistant', 'Model text the admin was never shown', 2, ['approval_state' => $paused, 'meta' => '{"provider":"gemini"}']);
    acmMessage($id, $admin, 'assistant', '   ', 3);
    acmMessage($id, $admin, 'user', 'Cancel BK-2', 4);
    acmMessage($id, $admin, 'assistant', '', 5, ['approval_state' => $paused, 'meta' => json_encode(['provider' => 'gemini', 'advisor_confirmation' => ['text' => 'Please confirm: 1. Cancel reservation BK-2.', 'locale' => 'en']])]);

    $response = acmOpen($admin, $id)->assertOk();

    expect(acmTexts($response))->toBe(['Cancel BK-1', 'Cancel BK-2', 'Please confirm: 1. Cancel reservation BK-2.'])
        ->and($response->getContent())->not->toContain('never shown');
});

it('returns the waiting actions as the chat did, and the chat accepts their ids', function () {
    $s = aatSeed();
    $this->freezeSecond();
    $paused = aatPauseForCancel($this, $s)->assertOk();
    $conversation = $paused->json('body.conversation_id');

    $opened = acmOpen($s['admin'], $conversation)->assertOk();

    expect($opened->json('body.pending_confirmation'))->toEqual($paused->json('body.pending_confirmation'))
        ->and(acmLast($opened)['text'])->toBe($paused->json('body.reply'))
        ->and(acmLast($opened)['sender'])->toBe('advisor');

    aatChat($this, $s, [
        'conversation_id' => $conversation,
        'decision' => 'confirm',
        'pending_ids' => $opened->json('body.pending_confirmation.ids'),
    ])->assertOk()->assertJsonPath('body.pending_confirmation', null);

    acmOpen($s['admin'], $conversation)->assertOk()->assertJsonPath('body.pending_confirmation', null);
});

it('shows the question but no waiting actions once 10 minutes have passed or another message dropped them', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s, ['Occupancy is 40%.'])->assertOk()->json('body.conversation_id');

    $this->travel(11)->minutes();
    $late = acmOpen($s['admin'], $conversation)->assertOk()->assertJsonPath('body.pending_confirmation', null);
    expect(acmLast($late)['text'])->toContain('Reply YES to confirm');

    $this->travelBack();
    $conversation = aatPauseForCancel($this, $s, ['Occupancy is 40%.'])->assertOk()->json('body.conversation_id');
    aatChat($this, $s, ['conversation_id' => $conversation, 'message' => "What's occupancy today?"])->assertOk();

    $dropped = acmOpen($s['admin'], $conversation)->assertOk()->assertJsonPath('body.pending_confirmation', null);
    expect(acmTexts($dropped))->toContain("What's occupancy today?");
});

it('keeps the question readable after the action was answered, which removes its summary from the pause', function () {
    $s = aatSeed();
    $paused = aatPauseForCancel($this, $s)->assertOk();
    $conversation = $paused->json('body.conversation_id');

    // A fake model never resolves the action the way a real run does.
    app(ConversationStore::class)->storeApprovalResults(
        $conversation,
        Conversation::participantType($s['admin']),
        $s['admin']->id,
        [new ToolResult('call_1', 'CancelReservationTool', [], 'Cancelled.')],
    );
    $row = DB::table('agent_conversation_messages')->where('conversation_id', $conversation)->whereNotNull('approval_state')->first();
    expect(json_decode($row->approval_state, true)['pending'])->toBe([]);

    $opened = acmOpen($s['admin'], $conversation)->assertOk()->assertJsonPath('body.pending_confirmation', null);

    expect(acmLast($opened)['text'])->toBe($paused->json('body.reply'));
});

it('changes nothing by opening a conversation', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->assertOk()->json('body.conversation_id');
    $other = acmConversation($s['admin'], ['title' => 'Older', 'updated_at' => now()->subDay()]);
    $snapshot = fn () => [
        DB::table('agent_conversations')->orderBy('id')->get()->all(),
        DB::table('agent_conversation_messages')->orderBy('id')->get()->all(),
    ];
    $order = fn () => collect($this->withHeaders(apiHeaders())->actingAs($s['admin'], 'sanctum')->getJson('/api/ai-advisor/conversations')->json('body.data'))->pluck('id')->all();
    $before = [$snapshot(), $order()];

    acmOpen($s['admin'], $conversation)->assertOk();
    acmOpen($s['admin'], $other)->assertOk();

    expect([$snapshot(), $order()])->toEqual($before);
});

it('answers not found for any conversation the history would not show', function () {
    [$admin, $hotel] = adminWithHotel();
    $colleague = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    $otherHotel = Hotel::create(['name' => 'Other', 'slug' => 'other-'.$admin->id, 'currency' => 'USD']);

    $hidden = [
        'another admin' => acmConversation($colleague),
        'another hotel' => acmConversation($admin, ['hotel_id' => $otherHotel->id]),
        'deleted' => acmConversation($admin, ['deleted_at' => now()]),
        'whatsapp' => acmConversation($admin, ['channel' => 'whatsapp']),
        'no channel' => acmConversation($admin, ['channel' => null]),
        'guest' => acmConversation($admin, ['participant_type' => 'guest', 'participant_id' => (string) Str::uuid7(), 'channel' => null]),
        'unknown' => (string) Str::uuid7(),
        'not an id' => 'not-an-id',
    ];

    foreach ($hidden as $label => $id) {
        if ($label !== 'unknown' && $label !== 'not an id') {
            acmMessage($id, $admin, 'user', "SECRET {$label}", 1);
        }

        acmOpen($admin, $id)->assertStatus(404)->assertJsonPath('message', 'Conversation not found.');
    }
});

it('only compares positions when before names a message of another conversation', function () {
    [$admin] = adminWithHotel();
    $mine = acmConversation($admin);
    acmMessage($mine, $admin, 'user', 'Mine 1', 1);
    acmMessage($mine, $admin, 'assistant', 'Mine 2', 2);
    $other = acmConversation($admin, ['channel' => 'whatsapp']);
    $theirs = acmMessage($other, $admin, 'user', 'SECRET other', 99);

    $response = acmOpen($admin, $mine, "?before={$theirs}")->assertOk();

    expect(acmTexts($response))->toBe(['Mine 1', 'Mine 2'])->and($response->getContent())->not->toContain('SECRET');
});

it('refuses an employee, a super admin\'s own token and an impersonation session', function () {
    [$admin, $hotel] = adminWithHotel();
    $id = acmThread($admin, 2);
    $employee = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id]);
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    acmOpen($employee, $id)->assertForbidden();
    assertSuperAdminRefused(acmOpen($superAdmin, $id));

    $token = impersonationTokenFor($this, $superAdmin, $admin);
    app('auth')->forgetGuards();
    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->getJson("/api/ai-advisor/conversations/{$id}")
        ->assertForbidden();
});

it('refuses a before that is not an id and a page size outside 1 to 100', function (string $query) {
    [$admin] = adminWithHotel();
    $id = acmThread($admin, 2);

    acmOpen($admin, $id, $query)->assertStatus(422);
})->with(['?before=abc', '?per_page=0', '?per_page=101']);

it('keeps reading when the account is out of credits, read-only or at its spend ceiling, and never calls the model', function () {
    [$owner, $account] = blAccount();
    $id = acmThread($owner, 4);
    AdminAdvisorAgent::fake()->preventStrayPrompts();
    $read = fn () => blCall($owner, 'GET', "/api/ai-advisor/conversations/{$id}")->assertOk()->assertJsonPath('body.messages.3.text', 'Message 4');
    crDrain($account);
    $read();

    $ceiling = Mockery::mock(AiSpendCeiling::class);
    $ceiling->shouldReceive('assertNotExceeded')->andThrow(new AiSpendCeilingExceededException(new HotelGroup, 12.0, 10.0));
    app()->instance(AiSpendCeiling::class, $ceiling);
    $read();

    $this->travelTo(now()->addDays((int) config('billing.trial_days') + 1));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours'])->assertStatus(402);
    $read();

    AdminAdvisorAgent::assertNeverPrompted();
    expect(crAvailable($account))->toBe(0);
});

it('opens a conversation of 500 messages inside a second with one page query', function () {
    [$admin] = adminWithHotel();
    $id = acmConversation($admin);
    $rows = array_map(fn (int $i) => acmRow($id, $admin, $i % 2 === 1 ? 'user' : 'assistant', "Message {$i}", $i), range(1, 500));

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('agent_conversation_messages')->insert($chunk);
    }

    DB::enableQueryLog();
    $started = microtime(true);
    $response = acmOpen($admin, $id)->assertOk();
    $elapsed = microtime(true) - $started;
    $onMessages = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'agent_conversation_messages'));

    expect(acmTexts($response))->toHaveCount(50)
        ->and($response->json('body.messages.49.text'))->toBe('Message 500')
        // The page itself, and the single latest-row look-up for waiting actions.
        ->and($onMessages)->toHaveCount(2)
        ->and($elapsed)->toBeLessThan(1.0);
});
