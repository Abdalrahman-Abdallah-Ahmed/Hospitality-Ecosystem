<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Enums\UserRole;
use App\Exceptions\AiSpendCeilingExceededException;
use App\Exceptions\DomainRuleException;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\AiActivity;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\User;
use App\Services\Ai\AdvisorTurn;
use App\Services\AiCost\AiSpendCeiling;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Models\Conversation;

/*
| Spec 043: an admin's advisor chat history. The list, rename and delete work
| only on the admin's own dashboard chats in the hotel the request works in;
| continuing a chat stays on POST /api/ai-advisor/chat.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Embeddings::fake();
});

/**
 * A conversation row as the package stores it, plus the columns spec 043 adds.
 *
 * @param  array<string, mixed>  $overrides
 */
function achConversation(User $admin, array $overrides = []): string
{
    $id = (string) Str::uuid7();

    DB::table('agent_conversations')->insert(array_merge([
        'id' => $id,
        'participant_type' => Conversation::participantType($admin),
        'participant_id' => $admin->id,
        'hotel_id' => $admin->hotel_id,
        'channel' => 'web',
        'title' => 'Chat '.substr($id, -8),
        'created_at' => now()->subHours(3),
        'updated_at' => now()->subHours(3),
        'deleted_at' => null,
    ], $overrides));

    return $id;
}

function achGet(User $user, string $uri = '/api/ai-advisor/conversations')
{
    return achSend($user, 'GET', $uri);
}

it('rejects an unauthenticated list request', function () {
    $this->withHeaders(apiHeaders())->getJson('/api/ai-advisor/conversations')->assertStatus(401);
});

it('lists the admin\'s chats, the most recently active first, with only id, title and times', function () {
    [$admin] = adminWithHotel();
    $old = achConversation($admin, ['title' => 'Occupancy', 'updated_at' => now()->subDays(2), 'created_at' => now()->subDays(3)]);
    $new = achConversation($admin, ['title' => 'Arrivals', 'updated_at' => now()->subMinutes(5)]);
    $mid = achConversation($admin, ['title' => 'Rooms', 'updated_at' => now()->subDay()]);

    $response = achGet($admin)->assertOk();

    expect(collect($response->json('body.data'))->pluck('id')->all())->toBe([$new, $mid, $old])
        ->and(array_keys($response->json('body.data.0')))->toBe(['id', 'title', 'created_at', 'last_active_at'])
        ->and($response->json('body.data.2.title'))->toBe('Occupancy')
        ->and($response->json('body.meta.total'))->toBe(3);
});

it('answers an empty list, not an error, for an admin who never used the advisor', function () {
    [$admin] = adminWithHotel();

    achGet($admin)->assertOk()->assertJsonPath('body.data', [])->assertJsonPath('body.meta.total', 0);
});

it('pages a long history', function () {
    [$admin] = adminWithHotel();

    foreach (range(1, 25) as $i) {
        achConversation($admin, ['updated_at' => now()->subMinutes($i)]);
    }

    expect(achGet($admin, '/api/ai-advisor/conversations?per_page=20')->assertOk()->json('body.data'))->toHaveCount(20);

    $second = achGet($admin, '/api/ai-advisor/conversations?per_page=20&page=2')->assertOk();

    expect($second->json('body.data'))->toHaveCount(5)
        ->and($second->json('body.meta.total'))->toBe(25);
});

it('lists only the chats of the admin, hotel and channel it should', function () {
    [$admin, $hotel] = adminWithHotel();
    $mine = achConversation($admin, ['title' => 'Mine']);

    // The same admin's chat in another hotel of the account.
    $other = Hotel::create(['name' => 'Other', 'slug' => 'other-'.$admin->id, 'currency' => 'USD']);
    achConversation($admin, ['hotel_id' => $other->id, 'title' => 'Other hotel']);

    // Another admin of the same hotel.
    $colleague = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    achConversation($colleague, ['title' => 'Colleague']);

    // The admin's WhatsApp thread, an old row with no channel, and a deleted chat.
    achConversation($admin, ['channel' => 'whatsapp', 'title' => 'WhatsApp']);
    achConversation($admin, ['channel' => null, 'title' => 'No channel']);
    achConversation($admin, ['deleted_at' => now()->subHour(), 'title' => 'Deleted']);

    // A guest's conversation.
    achConversation($admin, ['participant_type' => 'guest', 'participant_id' => (string) Str::uuid7(), 'channel' => null, 'title' => 'Guest']);

    $titles = collect(achGet($admin)->assertOk()->json('body.data'))->pluck('title')->all();

    expect($titles)->toBe(['Mine']);
});

it('keeps listing when the account is out of credits, read-only or at its spend ceiling, and never calls the model', function () {
    [$owner, $account] = blAccount();
    achConversation($owner, ['title' => 'Still here']);
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    crDrain($account);
    blCall($owner, 'GET', '/api/ai-advisor/conversations')->assertOk()->assertJsonPath('body.data.0.title', 'Still here');

    $ceiling = Mockery::mock(AiSpendCeiling::class);
    $ceiling->shouldReceive('assertNotExceeded')->andThrow(new AiSpendCeilingExceededException(new HotelGroup, 12.0, 10.0));
    app()->instance(AiSpendCeiling::class, $ceiling);
    blCall($owner, 'GET', '/api/ai-advisor/conversations')->assertOk();

    $this->travelTo(now()->addDays((int) config('billing.trial_days') + 1));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours'])->assertStatus(402);
    blCall($owner, 'GET', '/api/ai-advisor/conversations')->assertOk()->assertJsonPath('body.data.0.title', 'Still here');

    AdminAdvisorAgent::assertNeverPrompted();
});

it('refuses an employee, a super admin\'s own token and an impersonation session', function () {
    [$admin, $hotel] = adminWithHotel();
    achConversation($admin);

    $employee = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id]);
    achGet($employee)->assertForbidden();

    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    assertSuperAdminRefused(achGet($superAdmin));

    $token = impersonationTokenFor($this, $superAdmin, $admin);
    app('auth')->forgetGuards();
    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->getJson('/api/ai-advisor/conversations')
        ->assertForbidden();
});

it('refuses an admin with no hotel the way the chat does', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => null]);

    $chat = $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')->postJson('/api/ai-advisor/chat', ['message' => 'Hi']);
    $list = achGet($admin);

    $list->assertForbidden();
    expect($list->json('message'))->toBe($chat->json('message'));
});

it('rejects a page size outside 1 to 100', function (int $perPage) {
    [$admin] = adminWithHotel();

    achGet($admin, "/api/ai-advisor/conversations?per_page={$perPage}")->assertStatus(422);
})->with([0, 101]);

function achSend(User $user, string $method, string $uri, array $payload = [])
{
    return test()->withHeaders(apiHeaders())->actingAs($user, 'sanctum')->json($method, $uri, $payload);
}

function achRow(string $id): ?object
{
    return DB::table('agent_conversations')->where('id', $id)->first();
}

/** @return list<string> */
function achHistoryIds(User $user): array
{
    return collect(achGet($user)->assertOk()->json('body.data'))->pluck('id')->all();
}

it('renames a chat, trimmed, without moving it in the history', function () {
    [$admin] = adminWithHotel();
    $oldest = achConversation($admin, ['title' => 'Old', 'updated_at' => now()->subDays(2)]);
    $mid = achConversation($admin, ['title' => 'Mid', 'updated_at' => now()->subDay()]);
    $newest = achConversation($admin, ['title' => 'New', 'updated_at' => now()->subMinutes(5)]);
    $before = achRow($oldest)->updated_at;

    $response = achSend($admin, 'PATCH', "/api/ai-advisor/conversations/{$oldest}", ['title' => '  Weekend occupancy  '])
        ->assertOk()
        ->assertJsonPath('message', 'Advisor conversation renamed successfully.')
        ->assertJsonPath('body.id', $oldest)
        ->assertJsonPath('body.title', 'Weekend occupancy');

    expect(achRow($oldest)->updated_at)->toBe($before)
        ->and(achHistoryIds($admin))->toBe([$newest, $mid, $oldest])
        ->and($response->json('body.last_active_at'))->toBe(achGet($admin)->json('body.data.2.last_active_at'));
});

it('accepts a title of exactly 50 characters', function () {
    [$admin] = adminWithHotel();
    $id = achConversation($admin);
    $title = str_repeat('é', 50);

    achSend($admin, 'PATCH', "/api/ai-advisor/conversations/{$id}", ['title' => $title])->assertOk();

    expect(achRow($id)->title)->toBe($title);
});

it('refuses an empty, blank, missing or too long title and keeps the old one', function (?string $title) {
    [$admin] = adminWithHotel();
    $id = achConversation($admin, ['title' => 'Keep me']);

    achSend($admin, 'PATCH', "/api/ai-advisor/conversations/{$id}", ['title' => $title])->assertStatus(422);

    expect(achRow($id)->title)->toBe('Keep me');
})->with([[''], ['   '], [null], [str_repeat('a', 51)]]);

it('deletes a chat softly: gone from the history and from every route, but still stored with its records', function () {
    [$admin] = adminWithHotel();
    $other = achConversation($admin, ['title' => 'Other']);
    $id = cmaStaffConversation($admin, [['role' => 'user', 'content' => 'Cancel BK-1'], ['role' => 'assistant', 'content' => 'Please confirm']]);
    DB::table('agent_conversations')->where('id', $id)->update(['hotel_id' => $admin->hotel_id, 'channel' => 'web']);
    $activity = AiActivity::create(['hotel_id' => $admin->hotel_id, 'category' => 'ai_run', 'agent' => 'admin_advisor', 'action' => 'run.completed', 'result' => 'succeeded', 'occurred_at' => now(), 'conversation_id' => $id]);
    $activityBefore = $activity->fresh()->getAttributes();
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    achSend($admin, 'DELETE', "/api/ai-advisor/conversations/{$id}")
        ->assertOk()
        ->assertJsonPath('message', 'Advisor conversation deleted successfully.')
        ->assertJsonPath('body', null);

    expect(achHistoryIds($admin))->toBe([$other])
        ->and(achRow($id)->deleted_at)->not->toBeNull()
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $id)->count())->toBe(2)
        ->and(AiActivity::withoutGlobalScope('hotel')->find($activity->id)->getAttributes())->toBe($activityBefore);

    achSend($admin, 'PATCH', "/api/ai-advisor/conversations/{$id}", ['title' => 'Back'])->assertStatus(404);
    achSend($admin, 'DELETE', "/api/ai-advisor/conversations/{$id}")->assertStatus(404);
    achSend($admin, 'POST', '/api/ai-advisor/chat', ['message' => 'hello', 'conversation_id' => $id])->assertStatus(404);
    achSend($admin, 'POST', '/api/ai-advisor/chat', ['decision' => 'confirm', 'conversation_id' => $id])->assertStatus(404);

    AdminAdvisorAgent::assertNeverPrompted();
});

it('leaves a chat deleted when its reply was already running at the time', function () {
    [$admin] = adminWithHotel();
    AdminAdvisorAgent::fake(['First.']);
    $id = achSend($admin, 'POST', '/api/ai-advisor/chat', ['message' => 'First question'])->json('body.conversation_id');
    $other = achConversation($admin, ['title' => 'Other']);

    AdminAdvisorAgent::fake([function () use ($id) {
        DB::table('agent_conversations')->where('id', $id)->update(['deleted_at' => now()]);

        return 'Done.';
    }]);

    achSend($admin, 'POST', '/api/ai-advisor/chat', ['message' => 'Second question', 'conversation_id' => $id])
        ->assertOk()
        ->assertJsonPath('body.reply', 'Done.');

    expect(achRow($id)->deleted_at)->not->toBeNull()
        ->and(achHistoryIds($admin))->toBe([$other]);
});

it('refuses a message or a confirmation that was waiting when its chat was deleted', function () {
    [$admin] = adminWithHotel();
    $id = achConversation($admin, ['deleted_at' => now()]);
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    foreach ([['yes', null], [null, 'confirm']] as [$message, $decision]) {
        try {
            app(AdvisorTurn::class)->handle($admin, $id, $message, $decision);
            $this->fail('A deleted chat must not run a turn.');
        } catch (DomainRuleException $e) {
            expect($e->status)->toBe(404)->and($e->getMessage())->toBe('Conversation not found.');
        }
    }

    AdminAdvisorAgent::assertNeverPrompted();
});

it('answers not found, and changes nothing, for the WhatsApp chat and another admin\'s chat', function () {
    [$admin, $hotel] = adminWithHotel();
    $colleague = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    $whatsApp = achConversation($admin, ['channel' => 'whatsapp', 'title' => 'WhatsApp']);
    $theirs = achConversation($colleague, ['title' => 'Theirs']);

    foreach ([$whatsApp, $theirs] as $id) {
        $before = achRow($id);

        achSend($admin, 'PATCH', "/api/ai-advisor/conversations/{$id}", ['title' => 'Hijacked'])
            ->assertStatus(404)->assertJsonPath('message', 'Conversation not found.');
        achSend($admin, 'DELETE', "/api/ai-advisor/conversations/{$id}")->assertStatus(404);

        expect(achRow($id))->toEqual($before);
    }
});

it('refuses rename and delete to an employee, a super admin\'s own token and an impersonation session', function () {
    [$admin, $hotel] = adminWithHotel();
    $id = achConversation($admin);
    $employee = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $hotel->id]);
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    $token = impersonationTokenFor($this, $superAdmin, $admin);

    foreach ([['PATCH', ['title' => 'Nope']], ['DELETE', []]] as [$method, $payload]) {
        achSend($employee, $method, "/api/ai-advisor/conversations/{$id}", $payload)->assertForbidden();
        assertSuperAdminRefused(achSend($superAdmin, $method, "/api/ai-advisor/conversations/{$id}", $payload));

        app('auth')->forgetGuards();
        $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
            ->json($method, "/api/ai-advisor/conversations/{$id}", $payload)
            ->assertForbidden();
    }

    expect(achRow($id)->title)->not->toBe('Nope')->and(achRow($id)->deleted_at)->toBeNull();
});

it('refuses rename and delete on a read-only subscription, while the list still works', function () {
    [$owner] = blAccount();
    $id = achConversation($owner, ['title' => 'Kept']);

    $this->travelTo(now()->addDays((int) config('billing.trial_days') + 1));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    blCall($owner, 'PATCH', "/api/ai-advisor/conversations/{$id}", ['title' => 'Changed'])->assertStatus(402);
    blCall($owner, 'DELETE', "/api/ai-advisor/conversations/{$id}")->assertStatus(402);
    blCall($owner, 'GET', '/api/ai-advisor/conversations')->assertOk()->assertJsonPath('body.data.0.title', 'Kept');

    expect(achRow($id)->title)->toBe('Kept')->and(achRow($id)->deleted_at)->toBeNull();
});

it('never lets a web chat renamed WhatsApp stand in for the WhatsApp conversation', function () {
    [$admin] = adminWithHotel();
    $web = achConversation($admin);

    achSend($admin, 'PATCH', "/api/ai-advisor/conversations/{$web}", ['title' => 'WhatsApp'])->assertOk();
    $whatsApp = app(AdvisorTurn::class)->whatsAppConversation($admin);

    expect($whatsApp)->not->toBe($web)
        ->and(achRow($whatsApp)->channel)->toBe('whatsapp')
        ->and(achHistoryIds($admin))->toBe([$web]);
});

it('lists, renames and deletes without calling the model or spending credits', function () {
    [$owner, $account] = blAccount();
    $id = achConversation($owner);
    AdminAdvisorAgent::fake()->preventStrayPrompts();
    $credits = crAvailable($account);

    achSend($owner, 'GET', '/api/ai-advisor/conversations')->assertOk();
    achSend($owner, 'PATCH', "/api/ai-advisor/conversations/{$id}", ['title' => 'Renamed'])->assertOk();
    achSend($owner, 'DELETE', "/api/ai-advisor/conversations/{$id}")->assertOk();

    AdminAdvisorAgent::assertNeverPrompted();
    expect(crAvailable($account))->toBe($credits);
});

it('lists an admin with 500 chats in one page query and one count query, well inside a second', function () {
    [$admin] = adminWithHotel();
    $rows = [];

    foreach (range(1, 500) as $i) {
        $rows[] = [
            'id' => (string) Str::uuid7(),
            'participant_type' => Conversation::participantType($admin),
            'participant_id' => $admin->id,
            'hotel_id' => $admin->hotel_id,
            'channel' => 'web',
            'title' => "Chat {$i}",
            'created_at' => now()->subMinutes($i),
            'updated_at' => now()->subMinutes($i),
        ];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('agent_conversations')->insert($chunk);
    }

    expect(Schema::hasIndex('agent_conversations', 'advisor_history_index'))->toBeTrue();

    DB::enableQueryLog();
    $started = microtime(true);
    $response = achGet($admin)->assertOk();
    $elapsed = microtime(true) - $started;
    $onHistory = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'agent_conversations'));

    expect($response->json('body.meta.total'))->toBe(500)
        ->and($response->json('body.data'))->toHaveCount(20)
        ->and($response->json('body.data.0.title'))->toBe('Chat 1')
        ->and($onHistory)->toHaveCount(2)
        ->and($elapsed)->toBeLessThan(1.0);
});
