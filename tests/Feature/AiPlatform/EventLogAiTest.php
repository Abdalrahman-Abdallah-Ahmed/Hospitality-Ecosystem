<?php

use App\Enums\AiAgentName;
use App\Enums\AiTriggerKind;
use App\Enums\EventResult;
use App\Support\Ai\AiActivityRecorder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/*
 * Spec 050, story 3: everything the AI did is in the one log, and
 * `actor_kind=ai_agent` is "AI activity only".
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('lists every kind of AI entry, and nothing else, as AI activity', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    $guest = gsGuest($hotel);
    $run = (string) Str::uuid7();

    AiActivityRecorder::run($run, AiAgentName::CONCIERGE, AiTriggerKind::GUEST_MESSAGE, $hotel->id, $guest, 'conv-a', EventResult::SUCCEEDED, null, ['requests' => 1, 'input_tokens' => 5, 'output_tokens' => 5, 'cached_tokens' => 0]);
    TenantContext::runForHotel($hotel->id, fn () => AiActivityRecorder::dataChange(AiAgentName::ADMIN_ADVISOR, 'CreateGuestTool', EventResult::REFUSED, 'refused', actedFor: $admin, reason: 'permission'));
    AiActivityRecorder::outreach('proactive.sent', $guest, $guest, 'SendProactiveMessageJob');

    $entries = collect(cmaRequest($this, $admin, 'GET', '/api/event-log?actor_kind=ai_agent')->assertOk()->json('body.data'))->keyBy('ai.category');

    expect($entries->keys()->sort()->values()->all())->toBe(['ai_run', 'data_change', 'guest_outreach'])
        ->and($entries['ai_run']['id'])->toBe($run)
        ->and($entries['ai_run']['ai'])->toMatchArray(['run_id' => $run, 'trigger_kind' => 'guest_message', 'conversation_id' => 'conv-a'])
        ->and($entries['ai_run']['ai']['usage']['requests'])->toBe(1)
        ->and($entries['ai_run']['subject'])->toBeNull()
        ->and($entries['ai_run']['actor'])->toBe(['type' => 'guest', 'id' => $guest->id, 'name' => 'Lina Haddad'])
        ->and($entries['data_change']['result'])->toBe('refused')
        ->and($entries['data_change']['reason'])->toBe('permission')
        ->and($entries['guest_outreach']['subject']['type'])->toBe('guest');
});

it('no longer has the AI activity list', function () {
    cmaRequest($this, cmaAdmin(cmaHotel()), 'GET', '/api/ai-activity')->assertNotFound();
});
