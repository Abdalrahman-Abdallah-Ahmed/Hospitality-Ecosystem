<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\AdvisorToolRouterAgent;
use App\Ai\Agents\ReplyRepairAgent;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use App\Services\Ai\AdvisorTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Models\Conversation;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Embeddings::fake();
});

function aiAdvisorApiHeaders(): array
{
    return ['X-API-KEY' => 'test-api-key'];
}

function adminWithOwnedHotelForAdvisor(): array
{
    $admin = User::factory()->role(UserRole::ADMIN)->create();
    $hotel = Hotel::create([
        'name' => 'Grand Harbor Hotel',
        'slug' => 'grand-harbor-'.$admin->id,
        'currency' => 'USD',
    ]);
    $admin->update(['hotel_id' => $hotel->id]);

    return [$admin->fresh(), $hotel];
}

it('rejects an unauthenticated chat request', function () {
    $this->withHeaders(aiAdvisorApiHeaders())->postJson('/api/ai-advisor/chat', ['message' => 'Hello'])
        ->assertStatus(401);
});

it('rejects a worker from chatting with the advisor', function () {
    $worker = User::factory()->role(UserRole::EMPLOYEE)->create();

    $this->withHeaders(aiAdvisorApiHeaders())->actingAs($worker, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'Hello'])
        ->assertStatus(403);
});

it('refuses a super admin\'s own token', function () {
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    assertSuperAdminRefused($this->withHeaders(aiAdvisorApiHeaders())->actingAs($superAdmin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'Hello']));
});

it('starts a new conversation and returns the reply', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    AdminAdvisorAgent::fake(['Here is some advice about your hotel.']);

    $response = $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'What should I do about late checkouts?']);

    $response->assertOk()
        ->assertJsonPath('body.reply', 'Here is some advice about your hotel.')
        ->assertJsonPath('body.conversation_id', fn ($id) => filled($id));

    expect(Conversation::where('participant_id', $admin->id)->count())->toBe(1);
});

it('continues an existing conversation belonging to the caller', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    AdminAdvisorAgent::fake(['First reply.']);

    $first = $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'First question']);

    $conversationId = $first->json('body.conversation_id');

    AdminAdvisorAgent::fake(['Second reply.']);

    $second = $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', [
            'message' => 'Follow-up question',
            'conversation_id' => $conversationId,
        ]);

    $second->assertOk()
        ->assertJsonPath('body.reply', 'Second reply.')
        ->assertJsonPath('body.conversation_id', $conversationId);

    expect(Conversation::where('participant_id', $admin->id)->count())->toBe(1);
});

it('rejects continuing a conversation that belongs to a different admin', function () {
    [$owner] = adminWithOwnedHotelForAdvisor();
    AdminAdvisorAgent::fake(['Private reply.']);

    $owned = $this->withHeaders(aiAdvisorApiHeaders())->actingAs($owner, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'Something private']);

    $conversationId = $owned->json('body.conversation_id');

    [$stranger] = adminWithOwnedHotelForAdvisor();

    $this->withHeaders(aiAdvisorApiHeaders())->actingAs($stranger, 'sanctum')
        ->postJson('/api/ai-advisor/chat', [
            'message' => 'Let me read your history',
            'conversation_id' => $conversationId,
        ])
        ->assertStatus(404);
});

it('keeps a WhatsApp advisor conversation per hotel, so a "yes" never confirms in another', function () {
    [$admin, $hotel] = adminWithOwnedHotelForAdvisor();
    $turn = app(AdvisorTurn::class);

    $first = $turn->whatsAppConversation($admin);

    expect(Conversation::find($first)->hotel_id)->toBe($hotel->id)
        ->and($turn->whatsAppConversation($admin))->toBe($first);

    $other = Hotel::create(['name' => 'Other', 'slug' => 'other-'.$admin->id, 'currency' => 'USD']);
    $admin->update(['hotel_id' => $other->id]);
    $moved = $turn->whatsAppConversation($admin->fresh());

    expect($moved)->not->toBe($first)
        ->and(Conversation::find($moved)->hotel_id)->toBe($other->id);
});

it('stamps a new web chat with its channel and a title of at most 50 characters in total', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    AdminAdvisorAgent::fake(['Reply.']);

    $id = $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', [
            'message' => 'alpha beta gamma delta epsilon zeta eta theta iota kappa lambda mu nu xi omicron',
        ])
        ->assertOk()
        ->json('body.conversation_id');

    $row = DB::table('agent_conversations')->where('id', $id)->first();

    expect($row->channel)->toBe('web')
        ->and(mb_strlen($row->title))->toBeLessThanOrEqual(50)
        ->and($row->title)->toStartWith('alpha beta');
});

it('stamps the admin\'s WhatsApp conversation with its channel', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();

    $id = app(AdvisorTurn::class)->whatsAppConversation($admin);

    expect(DB::table('agent_conversations')->where('id', $id)->value('channel'))->toBe('whatsapp');
});

it('never mistakes a web chat titled WhatsApp for the WhatsApp conversation', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    AdminAdvisorAgent::fake(['Reply.']);

    $web = $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'WhatsApp'])
        ->json('body.conversation_id');

    expect(DB::table('agent_conversations')->where('id', $web)->value('title'))->toBe('WhatsApp');

    $whatsApp = app(AdvisorTurn::class)->whatsAppConversation($admin);

    expect($whatsApp)->not->toBe($web)
        ->and(app(AdvisorTurn::class)->whatsAppConversation($admin))->toBe($whatsApp);
});

it('continues an older chat chosen from the history, keeps its messages and puts it first', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    $chat = fn (array $payload) => $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', $payload);
    $history = fn () => $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/ai-advisor/conversations')->assertOk()->json('body.data');

    AdminAdvisorAgent::fake(['About Friday.']);
    $older = $chat(['message' => 'How busy are we on Friday?'])->json('body.conversation_id');

    $this->travel(1)->hours();
    AdminAdvisorAgent::fake(['Three arrivals.']);
    $newer = $chat(['message' => 'Who arrives tomorrow?'])->json('body.conversation_id');

    expect(collect($history())->pluck('id')->all())->toBe([$newer, $older]);

    $this->travel(1)->hours();
    AdminAdvisorAgent::fake(['And Saturday is quieter.']);
    $chat(['message' => 'and for Saturday?', 'conversation_id' => $older])
        ->assertOk()
        ->assertJsonPath('body.conversation_id', $older)
        ->assertJsonPath('body.reply', 'And Saturday is quieter.');

    expect(collect($history())->pluck('id')->all())->toBe([$older, $newer])
        ->and(DB::table('agent_conversation_messages')->where('conversation_id', $older)->count())->toBe(4)
        ->and(DB::table('agent_conversations')->where('participant_id', $admin->id)->count())->toBe(2);
});

it('refuses the admin\'s own WhatsApp conversation on the web chat, for a message and for a decision', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    $whatsApp = app(AdvisorTurn::class)->whatsAppConversation($admin);
    AdminAdvisorAgent::fake()->preventStrayPrompts();

    foreach ([['message' => 'yes'], ['decision' => 'confirm']] as $payload) {
        $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
            ->postJson('/api/ai-advisor/chat', [...$payload, 'conversation_id' => $whatsApp])
            ->assertStatus(404)
            ->assertJsonPath('message', 'Conversation not found.');
    }

    AdminAdvisorAgent::assertNeverPrompted();
});

it('refuses a chat of the same admin in another hotel', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    $other = Hotel::create(['name' => 'Elsewhere', 'slug' => 'elsewhere-'.$admin->id, 'currency' => 'USD']);
    $id = (string) Str::uuid7();
    DB::table('agent_conversations')->insert([
        'id' => $id, 'participant_type' => Conversation::participantType($admin), 'participant_id' => $admin->id,
        'hotel_id' => $other->id, 'channel' => 'web', 'title' => 'Elsewhere', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->withHeaders(aiAdvisorApiHeaders())->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'Hello', 'conversation_id' => $id])
        ->assertStatus(404);
});

/*
| Spec 053, US4: the reply's language follows the admin, and what the model
| reads is English whatever language the request is in.
*/

/** The language ThisConversation told the model to reply in, on the last prompt. */
function advisorReplyLanguage(): ?string
{
    $language = null;
    AdminAdvisorAgent::assertPrompted(function ($prompt) use (&$language) {
        preg_match('/this message: (\w+)/', (string) $prompt->agent->instructions(), $match);
        $language = $match[1] ?? null;

        return true;
    });

    return $language;
}

it('replies in the language of the message, and in the admin\'s own when it has no letters', function (string $message, string $own, string $expected) {
    [$admin, $hotel] = adminWithOwnedHotelForAdvisor();
    // The hotel speaks the other language, and so does the header: neither decides.
    hotelSpeaks($hotel, $own === 'ar' ? 'en' : 'ar');
    $admin->forceFill(['locale' => $own])->save();
    AdminAdvisorAgent::fake([$expected === 'Arabic' ? 'تم.' : 'Done.']);

    $this->withHeaders([...aiAdvisorApiHeaders(), 'X-Locale' => $own === 'ar' ? 'en' : 'ar'])->actingAs($admin->fresh(), 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => $message])
        ->assertOk()
        ->assertJsonPath('body.reply', $expected === 'Arabic' ? 'تم.' : 'Done.');

    expect(advisorReplyLanguage())->toBe($expected);
})->with([
    'an Arabic message' => ['من يصل اليوم؟', 'en', 'Arabic'],
    'an English message' => ['Who arrives today?', 'ar', 'English'],
    'a number, Arabic user' => ['204', 'ar', 'Arabic'],
    'a number, English user' => ['204', 'en', 'English'],
    'a number in Eastern digits, English user' => ['٢٠٤', 'en', 'English'],
    'an emoji, Arabic user' => ['👍', 'ar', 'Arabic'],
]);

it('replies to an image alone in the admin\'s own language', function (string $own, string $expected, string $reply) {
    [$admin] = adminWithOwnedHotelForAdvisor();
    $admin->forceFill(['locale' => $own])->save();
    AdminAdvisorAgent::fake([$reply]);
    ReplyRepairAgent::fake();

    $result = app(AdvisorTurn::class)->handle($admin->fresh(), null, '', attachments: [Image::fromBase64(base64_encode('x'), 'image/png')]);

    // The request sent with the image is ours and English: it must not make the guard repair an Arabic reply.
    expect($result->reply)->toBe($reply)
        ->and(advisorReplyLanguage())->toBe($expected);
    AdminAdvisorAgent::assertPrompted(fn ($prompt) => $prompt->prompt === AdminAdvisorAgent::IMAGE_ONLY_REQUEST);
    ReplyRepairAgent::assertNeverPrompted();
})->with([
    'Arabic user' => ['ar', 'Arabic', 'ما هو رقم هاتف النزيل؟'],
    'English user' => ['en', 'English', 'What is the guest\'s phone number?'],
]);

it('runs the model and its tools in English, then restores the request\'s language', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    $during = [];
    AdvisorToolRouterAgent::fake(function () use (&$during) {
        $during[] = app()->getLocale();

        return ['groups' => [], 'confidence' => 'low'];
    });
    AdminAdvisorAgent::fake(function () use (&$during) {
        $during[] = app()->getLocale();

        return 'Done.';
    });

    $this->withHeaders([...aiAdvisorApiHeaders(), 'X-Locale' => 'ar'])->actingAs($admin, 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'Hello'])
        ->assertOk()
        ->assertJsonPath('message', 'رد المستشار الذكي.');

    expect($during)->toBe(['en', 'en']);
});

it('gives the model a tool\'s refusal in English when the request is in Arabic', function () {
    $s = aatSeed();
    $recommendation = rapRecommendation($s['reservation'], rapActivity($s['hotel']), 'sent');
    $refusal = null;
    AdvisorToolRouterAgent::fake([['groups' => [], 'confidence' => 'low']]);
    // The faked model runs no tools, so the real one is called where a model would call it.
    AdminAdvisorAgent::fake(function () use ($s, $recommendation, &$refusal) {
        $refusal = aatCall(aatTool($s['admin'], 'DecideRecommendationTool'), ['recommendation_id' => $recommendation->id, 'action' => 'approve']);

        return 'It was already offered.';
    });

    $this->withHeaders([...aiAdvisorApiHeaders(), 'X-Locale' => 'ar'])->actingAs($s['admin'], 'sanctum')
        ->postJson('/api/ai-advisor/chat', ['message' => 'Approve that recommendation'])
        ->assertOk();

    expect($refusal)->toStartWith('Not done: This recommendation can no longer be approved (status: sent)');
});

it('restores the request\'s language when the model fails', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    AdminAdvisorAgent::fake([fn () => throw new RuntimeException('provider down')]);
    app()->setLocale('ar');

    expect(fn () => app(AdvisorTurn::class)->handle($admin, null, 'Hello'))->toThrow(RuntimeException::class, 'provider down')
        ->and(app()->getLocale())->toBe('ar');
});

it('refuses in the request\'s language', function () {
    [$admin] = adminWithOwnedHotelForAdvisor();
    AdminAdvisorAgent::fake(['Done.']);
    $chat = fn (array $payload) => $this->withHeaders([...aiAdvisorApiHeaders(), 'X-Locale' => 'ar'])
        ->actingAs($admin, 'sanctum')->postJson('/api/ai-advisor/chat', $payload);

    $conversation = $chat(['message' => 'Hello'])->json('body.conversation_id');

    $chat(['conversation_id' => $conversation, 'decision' => 'confirm'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'لا يوجد إجراء ينتظر التأكيد.');
    $chat(['conversation_id' => (string) Str::uuid(), 'message' => 'Hello'])
        ->assertStatus(404)
        ->assertJsonPath('message', 'لم يُعثر على المحادثة.');
});
