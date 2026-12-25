<?php

use App\Enums\AttributionMethod;
use App\Enums\OutcomeType;
use App\Models\EventLog;
use App\Models\ProactiveMessage;
use App\Models\Recommendation;
use App\Models\RecommendationOutcome;
use App\Services\RecommendationOutcomeService;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * SPEC-083 R5: what the Concierge offered a guest, how they answered, and
 * every proactive message sent or skipped, as guest_outreach entries.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    rapPitchingOn();
});

function outreachRows()
{
    return aiEntries()->where('ai_category', 'guest_outreach')->orderBy('occurred_at')->orderBy('created_at')->get();
}

it('records a pitch the guest received, targeting the recommendation', function () {
    $hotel = cmaHotel();
    [$guest, $reservation] = rapInHouseStay($hotel);
    $recommendation = rapRecommendation($reservation, rapActivity($hotel, 'Snorkeling'), 'approved');

    rapPitch($guest, $reservation);

    $row = outreachRows()->sole();

    expect($row->event_type)->toBe('pitch.offered')
        ->and($row->ai_agent->value)->toBe('concierge')
        ->and($row->result->value)->toBe('succeeded')
        ->and($row->subject_id)->toBe($recommendation->id)
        ->and($row->actor_id)->toBe($guest->id)
        ->and($row->hotel_id)->toBe($hotel->id);
});

it('records how the guest answered a pitch', function (string $action, string $expected) {
    $hotel = cmaHotel();
    [$guest, $reservation] = rapInHouseStay($hotel);
    rapRecommendation($reservation, rapActivity($hotel, 'Snorkeling'), 'approved');
    $turn = rapPitch($guest, $reservation);

    // occurred_at has one-second precision: without this the offer and the
    // answer can share a second and come back in either order.
    $this->travel(1)->seconds();

    rapGuestSays($turn, $reservation, $action);

    expect(outreachRows()->pluck('event_type')->all())->toBe(['pitch.offered', $expected]);
})->with([
    'accepted' => ['accepted', 'pitch.accepted'],
    'declined' => ['rejected', 'pitch.declined'],
]);

it('records a pitch that went unanswered until the guest left', function () {
    $hotel = cmaHotel();
    [$guest, $reservation] = rapInHouseStay($hotel);
    $recommendation = rapRecommendation($reservation, rapActivity($hotel, 'Snorkeling'), 'approved');
    rapPitch($guest, $reservation);

    app(RecommendationOutcomeService::class)->record($recommendation->fresh(), OutcomeType::EXPIRED, AttributionMethod::CONVERSATIONAL);

    expect(outreachRows()->pluck('event_type')->last())->toBe('pitch.no_answer');
});

it('records proactive messages sent and skipped, with no run and the skip reason', function () {
    $hotel = cmaHotel();
    [$guest] = rapInHouseStay($hotel);

    $message = tap((new ProactiveMessage)->forceFill([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'trigger' => 'first_morning',
        'event_key' => 'first_morning:1',
        'status' => 'scheduled',
        'due_at' => now(),
        'valid_until' => now()->addHours(3),
    ]))->save();

    $message->forceFill(['status' => 'skipped', 'reason' => 'quiet_hours'])->save();
    $message->forceFill(['status' => 'skipped', 'reason' => 'quiet_hours'])->save();

    $sent = tap((new ProactiveMessage)->forceFill([
        'hotel_id' => $hotel->id,
        'guest_id' => $guest->id,
        'trigger' => 'mid_stay',
        'event_key' => 'mid_stay:1',
        'status' => 'sending',
        'due_at' => now(),
        'valid_until' => now()->addHours(3),
    ]))->save();
    $sent->forceFill(['status' => 'sent', 'sent_at' => now(), 'body' => 'Enjoying your stay?'])->save();

    $rows = outreachRows();

    expect($rows->pluck('event_type')->all())->toBe(['proactive.skipped', 'proactive.sent'])
        ->and($rows[0]->reason)->toBe('quiet_hours')
        ->and($rows[0]->subject_id)->toBe($message->id)
        ->and($rows[0]->ai_run_id)->toBeNull()
        ->and($rows[0]->ai_tool)->toBe('SendProactiveMessageJob')
        ->and($rows[0]->ai_agent->value)->toBe('concierge')
        ->and($rows[0]->actor_id)->toBe($guest->id)
        ->and(json_encode($rows[1]->getAttributes()))->not->toContain('Enjoying your stay');
});

it('lists a guest\'s answer to a pitch once, with the outcome\'s fields (spec 050)', function () {
    $hotel = cmaHotel();
    [$guest, $reservation] = rapInHouseStay($hotel);
    rapRecommendation($reservation, rapActivity($hotel, 'Snorkeling'), 'approved');
    $turn = rapPitch($guest, $reservation);
    rapGuestSays($turn, $reservation, 'rejected');

    // Only the row written when the offer was sent: the answer has none.
    $own = EventLog::withoutGlobalScope('hotel')->where('event_type', 'like', 'recommendation_outcome.%')->pluck('event_type');
    $answer = outreachRows()->firstWhere('event_type', 'pitch.declined');

    expect($own->all())->toBe(['recommendation_outcome.created'])
        ->and($answer->changes['outcome']['to'])->toBe('declined')
        ->and($answer->actor_id)->toBe($guest->id);
});

it('keeps the outcome\'s own entry for a recommendation nobody pitched (spec 050)', function () {
    $hotel = cmaHotel();
    [, $reservation] = rapInHouseStay($hotel);
    $recommendation = rapRecommendation($reservation, rapActivity($hotel, 'Diving'), 'approved');

    app(RecommendationOutcomeService::class)->record($recommendation, OutcomeType::DECLINED, AttributionMethod::CONVERSATIONAL, attributes: ['confidence' => 0.9]);

    expect(EventLog::withoutGlobalScope('hotel')->where('event_type', 'recommendation_outcome.created')->count())->toBe(1)
        ->and(outreachRows())->toHaveCount(0);
});

it('keeps a staff member\'s recorded answer under their own name (spec 050)', function () {
    $hotel = cmaHotel();
    $admin = cmaAdmin($hotel);
    [$guest, $reservation] = rapInHouseStay($hotel);
    rapRecommendation($reservation, rapActivity($hotel, 'Snorkeling'), 'approved');
    $turn = rapPitch($guest, $reservation);
    $this->actingAs($admin);

    // What the chat captured outranks the desk, so start with no outcome.
    RecommendationOutcome::query()->delete();
    $recommendation = Recommendation::findOrFail($turn->staged()->recommendationId);

    foreach (['first reason', 'SECRET words'] as $reason) {
        app(RecommendationOutcomeService::class)->record($recommendation, OutcomeType::DECLINED, AttributionMethod::STAFF, attributes: ['decline_reason' => $reason, 'recorded_by_user_id' => $admin->id]);
    }

    $entry = EventLog::withoutGlobalScope('hotel')->where('event_type', 'recommendation_outcome.updated')->sole();

    expect($entry->actor_id)->toBe($admin->id)
        ->and($entry->actor_kind->value)->toBe('user')
        ->and(outreachRows()->pluck('event_type')->all())->toBe(['pitch.offered']);

    $body = cmaRequest($this, $admin, 'GET', '/api/event-log?subject_type=recommendation-outcome')->assertOk()->getContent();

    expect($body)->not->toContain('SECRET words')->toContain('decline_reason');
});
