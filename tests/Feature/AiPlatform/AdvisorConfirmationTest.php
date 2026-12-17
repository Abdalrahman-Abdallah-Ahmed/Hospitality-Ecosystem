<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Enums\InboundMessageStatus;
use App\Enums\ReservationStatus;
use App\Enums\SenderType;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\WhatsAppInboundMessage;
use App\Services\Ai\AdvisorTurn;
use App\Services\Metering\MeteringService;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\ToolCall;

/*
 * SPEC-055 FR-017, SC-009: hard-to-reverse actions wait for the admin's
 * confirmation. The tool pauses before it runs; only the admin's very next
 * message, within 10 minutes, can confirm it; anything else leaves it undone;
 * a confirmation is used once; at most 10 actions wait for one "yes".
 *
 * With a faked model, laravel/ai records the decision but does not run the
 * paused tool itself, so these tests check which decision the advisor sends
 * and what the admin is told. The tools' own effects are covered by
 * AdminWriteToolsTest and AdminToolParityTest.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Http::fake();
    Queue::fake();
});

function aatDecided(string $action, ?string $resultContains = null): Closure
{
    return function (AgentPrompt $prompt) use ($action, $resultContains) {
        $decision = $prompt->approvalDecisions?->get('*');

        return $decision !== null
            && $decision->action === $action
            && ($resultContains === null || str_contains((string) $decision->result, $resultContains));
    };
}

it('pauses a cancellation with a summary written from the records, and changes nothing yet', function () {
    $s = aatSeed();
    $this->freezeSecond();

    $response = aatPauseForCancel($this, $s)->assertOk();

    expect($response->json('body.pending_confirmation.ids'))->toBe(['call_1'])
        ->and($response->json('body.pending_confirmation.items.0.summary'))
        ->toBe("Cancel reservation {$s['code']} for Alpha Alphason: 1 room(s) (Deluxe unassigned), arriving {$s['reservation']->arrival_date->toDateString()}.")
        ->and($response->json('body.reply'))->toContain('Reply YES to confirm or NO to cancel')
        ->and($response->json('body.pending_confirmation.expires_at'))->toBe(now()->addMinutes(10)->toIso8601String())
        ->and($s['reservation']->fresh()->status)->toBe(ReservationStatus::CONFIRMED);
});

it('runs the paused action when the admin confirms within 10 minutes', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');
    $this->travel(9)->minutes();

    $reply = aatChat($this, $s, ['conversation_id' => $conversation, 'decision' => 'confirm'])->assertOk();

    AdminAdvisorAgent::assertPrompted(aatDecided('approve'));
    expect($reply->json('body.pending_confirmation'))->toBeNull();
});

it('accepts a plain "yes", in English or Arabic, as the confirmation', function (string $yes) {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');

    aatChat($this, $s, ['conversation_id' => $conversation, 'message' => $yes])->assertOk();

    AdminAdvisorAgent::assertPrompted(aatDecided('approve'));
})->with(['yes', 'YES!', 'Go ahead.', 'نعم', 'موافق']);

it('does nothing when the confirmation comes after 10 minutes, and says it expired', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');
    $this->travel(11)->minutes();

    aatChat($this, $s, ['conversation_id' => $conversation, 'message' => 'yes'])->assertOk();

    AdminAdvisorAgent::assertPrompted(aatDecided('reject', 'after the 10-minute window'));
    AdminAdvisorAgent::assertNotPrompted(aatDecided('approve'));
});

it('does nothing when the admin declines', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');

    aatChat($this, $s, ['conversation_id' => $conversation, 'decision' => 'decline'])->assertOk();

    AdminAdvisorAgent::assertPrompted(aatDecided('reject', 'declined'));
    AdminAdvisorAgent::assertNotPrompted(aatDecided('approve'));
});

it('drops the waiting action when the admin says anything else, so a later "yes" confirms nothing', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s, ['Occupancy is 40%.', 'Yes to what?'])->json('body.conversation_id');

    aatChat($this, $s, ['conversation_id' => $conversation, 'message' => "What's occupancy today?"])->assertOk();
    aatChat($this, $s, ['conversation_id' => $conversation, 'message' => 'yes'])->assertOk();

    AdminAdvisorAgent::assertNotPrompted(aatDecided('approve'));
    AdminAdvisorAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->prompt === 'yes' && $prompt->approvalDecisions === null);
});

it('does not take "yes, but change the date" as a confirmation', function () {
    expect(AdvisorTurn::classify('yes but change the date'))->toBeNull()
        ->and(AdvisorTurn::classify('Yes.'))->toBe('confirm')
        ->and(AdvisorTurn::classify("don't"))->toBe('decline')
        ->and(AdvisorTurn::classify('لا'))->toBe('decline');
});

it('uses a confirmation once: confirming again finds nothing waiting', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');

    aatChat($this, $s, ['conversation_id' => $conversation, 'decision' => 'confirm'])->assertOk();

    aatChat($this, $s, ['conversation_id' => $conversation, 'decision' => 'confirm'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'There is nothing waiting for confirmation.')
        ->assertJsonMissingPath('errors');
});

it('refuses a confirmation of a list the admin did not see', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');

    aatChat($this, $s, ['conversation_id' => $conversation, 'decision' => 'confirm', 'pending_ids' => ['call_1', 'call_2']])
        ->assertStatus(409)
        ->assertJsonPath('body.pending_confirmation.ids', ['call_1']);

    // The key is always present on this 409 (the frontend relies on it).

    AdminAdvisorAgent::assertNotPrompted(aatDecided('approve'));
});

it('writes the confirmation in Arabic when the admin writes in Arabic', function () {
    $s = aatSeed();

    $response = aatPauseForCancel($this, $s, ['تم.'], 'ألغِ الحجز')->assertOk();

    expect($response->json('body.pending_confirmation.locale'))->toBe('ar')
        ->and($response->json('body.reply'))->toContain('يرجى التأكيد')
        ->and($response->json('body.pending_confirmation.items.0.summary'))->toContain("إلغاء الحجز {$s['code']}");
});

it('refuses more than 10 actions at once and has the advisor ask again in batches', function () {
    $s = aatSeed();
    $many = fn () => AgentResponse::fakeWithPendingApprovals(collect(range(1, 12))->map(fn (int $i) => new PendingApproval("call_{$i}", 'CheckOutTool', [], "Check out reservation R{$i}.")));
    $batch = AgentResponse::fakeWithPendingApprovals(collect(range(1, 10))->map(fn (int $i) => new PendingApproval("call_b{$i}", 'CheckOutTool', [], "Check out reservation B{$i}.")));

    // Too many, then a batch of 10.
    AdminAdvisorAgent::fake([$many(), $batch]);

    $response = aatChat($this, $s, ['message' => 'Check out all departures'])->assertOk();

    AdminAdvisorAgent::assertPrompted(aatDecided('reject', 'at most 10'));
    expect($response->json('body.pending_confirmation.ids'))->toHaveCount(10);

    // Too many three times in a row: the turn stops with a fixed answer.
    AdminAdvisorAgent::fake([$many(), $many(), $many(), 'unused']);

    $stopped = aatChat($this, $s, ['message' => 'Check out everyone'])->assertOk();

    expect($stopped->json('body.reply'))->toContain('at most 10')
        ->and($stopped->json('body.pending_confirmation'))->toBeNull();
});

it('asks for and takes the confirmation over WhatsApp, with "YES" as the next message', function () {
    $s = aatSeed();
    $s['admin']->update(['phone' => '+201000000777']);
    $sent = [];

    $this->mock(WhatsAppMessageService::class, function ($mock) use (&$sent) {
        $mock->shouldReceive('send')->andReturnUsing(function (string $to, string $text) use (&$sent) {
            $sent[] = $text;
        });
    });

    AdminAdvisorAgent::fake([new ToolCall('call_wa', 'CancelReservationTool', ['code' => $s['code']]), 'Cancelled.']);

    $job = fn (string $text) => (new ProcessInboundWhatsAppMessageJob(
        inbound: WhatsAppInboundMessage::create(['phone_number' => '+201000000777', 'status' => InboundMessageStatus::RECEIVED]),
        phoneNumber: '+201000000777',
        messageText: $text,
        senderType: SenderType::ADMIN,
        sender: $s['admin'],
        hotel: $s['hotel'],
        reservation: null,
        devicePaired: true,
    ))->handle(app(WhatsAppMessageService::class), app(MeteringService::class));

    $job("Cancel {$s['code']}");

    expect($sent[0] ?? '')->toContain("Cancel reservation {$s['code']}")
        ->and($sent[0] ?? '')->toContain('Reply YES');

    $job('YES');

    AdminAdvisorAgent::assertPrompted(aatDecided('approve'));
    expect($sent[1] ?? '')->toBe('Cancelled.');
});

it('tells the admin a turn could not be finished instead of sending a blank reply', function () {
    // Found by the first AI evaluation run (spec 040): a turn that ran out of
    // steps ended with no text.
    AdminAdvisorAgent::fake(['']);

    aatChat($this, aatSeed(), ['message' => 'Do everything at once'])
        ->assertOk()
        ->assertJsonPath('body.reply', 'I could not finish that request. Please try again, or ask for fewer things at once.');
});

/*
| Spec 043, User Story 4: the question the admin was shown is kept on the
| paused turn, so a reopened conversation can show it, and what still waits can
| be worked out again.
*/

function aatPausedRow(string $conversationId): object
{
    $row = DB::table('agent_conversation_messages')
        ->where('conversation_id', $conversationId)
        ->whereNotNull('approval_state')
        ->orderByDesc('id')
        ->first();

    expect($row)->not->toBeNull();

    return $row;
}

it('keeps the question the admin was shown on the paused turn, in the language it was asked in', function (string $message, string $locale) {
    $s = aatSeed();

    $response = aatPauseForCancel($this, $s, message: $message)->assertOk();
    $row = aatPausedRow($response->json('body.conversation_id'));
    $meta = json_decode($row->meta, true);

    expect($meta['advisor_confirmation'])->toEqual(['text' => $response->json('body.reply'), 'locale' => $locale])
        ->and($meta['provider'] ?? null)->not->toBeNull()
        ->and($row->content)->toBe('')
        ->and(array_keys(json_decode($row->approval_state, true)['pending']))->toBe(['call_1']);
})->with([['Cancel it', 'en'], ['ألغِ الحجز', 'ar']]);

it('does not send the saved question to the model on the next turn', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->assertOk()->json('body.conversation_id');

    $history = app(ConversationStore::class)->getLatestConversationMessages($conversation, 20)
        ->map(fn ($message) => (string) ($message->content ?? ''))
        ->implode("\n");

    expect($history)->not->toContain('Reply YES to confirm');
});

it('reports the waiting actions exactly as the chat did, while they wait', function () {
    $s = aatSeed();
    $this->freezeSecond();

    $response = aatPauseForCancel($this, $s)->assertOk();

    expect(app(AdvisorTurn::class)->waitingConfirmation($response->json('body.conversation_id')))
        ->toEqual($response->json('body.pending_confirmation'));
});

it('reports nothing waiting after 10 minutes', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');
    $this->travel(11)->minutes();

    expect(app(AdvisorTurn::class)->waitingConfirmation($conversation))->toBeNull();
});

it('reports nothing waiting once another message dropped the actions', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s, ['Occupancy is 40%.'])->json('body.conversation_id');

    aatChat($this, $s, ['conversation_id' => $conversation, 'message' => "What's occupancy today?"])->assertOk();

    expect(app(AdvisorTurn::class)->waitingConfirmation($conversation))->toBeNull();
});

it('reports nothing waiting once the admin answered', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');

    aatChat($this, $s, ['conversation_id' => $conversation, 'decision' => 'confirm'])->assertOk();

    expect(app(AdvisorTurn::class)->waitingConfirmation($conversation))->toBeNull();
});

it('keeps the language of the turn when a guest has an Arabic name', function () {
    $s = aatSeed();
    $s['guest']->update(['first_name' => 'محمد', 'last_name' => 'العلي']);

    $response = aatPauseForCancel($this, $s)->assertOk();

    expect($response->json('body.pending_confirmation.items.0.summary'))->toContain('محمد')
        ->and($response->json('body.pending_confirmation.locale'))->toBe('en')
        ->and(app(AdvisorTurn::class)->waitingConfirmation($response->json('body.conversation_id'))['locale'])->toBe('en');
});

it('still reports waiting actions for a pause that has no saved question', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');
    $row = aatPausedRow($conversation);
    $meta = json_decode($row->meta, true);
    unset($meta['advisor_confirmation']);
    DB::table('agent_conversation_messages')->where('id', $row->id)->update(['meta' => json_encode($meta)]);

    expect(app(AdvisorTurn::class)->waitingConfirmation($conversation)['ids'])->toBe(['call_1']);
});

it('adds the question without rewriting the provider blocks the paused turn keeps', function () {
    $s = aatSeed();
    $conversation = aatPauseForCancel($this, $s)->json('body.conversation_id');
    $row = aatPausedRow($conversation);

    // What a provider's raw blocks look like: an empty object must stay one.
    DB::table('agent_conversation_messages')->where('id', $row->id)->update([
        'meta' => '{"provider":"gemini","provider_content_blocks":[{"functionCall":{"name":"CancelReservationTool","args":{}}}]}',
    ]);

    (new ReflectionMethod(AdvisorTurn::class, 'rememberQuestion'))->invoke(app(AdvisorTurn::class), $conversation, 'Please confirm.', 'en');
    $raw = (string) aatPausedRow($conversation)->meta;

    expect($raw)->toContain('"args": {}')
        ->and(json_decode($raw, true)['advisor_confirmation'])->toEqual(['text' => 'Please confirm.', 'locale' => 'en'])
        ->and(json_decode($raw, true)['provider'])->toBe('gemini');
});
