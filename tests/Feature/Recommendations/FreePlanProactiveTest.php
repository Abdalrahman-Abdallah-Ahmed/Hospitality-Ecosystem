<?php

use App\Enums\ProactiveSkipReason;
use App\Jobs\EvaluateProactiveTriggersJob;
use App\Models\ProactiveMessage;
use App\Services\Billing\Subscriptions;
use App\Services\Proactive\ProactiveGuardrails;
use App\Services\Proactive\ProactiveTriggerFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 044, FR-012: a plan without proactive messages sends none.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

it('sends no proactive messages for a Free account', function () {
    blFreePlan();
    [, $account, [$hotel]] = blAccount();
    rapProactiveOn($hotel);
    app(Subscriptions::class)->moveToFree($account->subscription, 'trial_ended');

    $this->mock(ProactiveTriggerFinder::class)->shouldNotReceive('find');

    app()->call([new EvaluateProactiveTriggersJob, 'handle']);
});

it('still evaluates them for a paid account', function () {
    [, $account, [$hotel]] = blAccount();
    rapProactiveOn($hotel);
    blActivate($account, blPlan('starter'));

    $this->mock(ProactiveTriggerFinder::class)->shouldReceive('find')->andReturn([]);

    app()->call([new EvaluateProactiveTriggersJob, 'handle']);
});

it('does not send a message scheduled during the trial once the account is on Free', function () {
    config(['pitching.enabled' => true]);
    blFreePlan();
    $hotel = rapProactiveOn(rapHotel());
    [$guest, $reservation, $stay] = rapInHouseStay($hotel);
    rapInbound($guest, now()->subHours(2));
    $recommendation = rapRecommendation($reservation, rapActivity($hotel), 'approved');
    $row = tap((new ProactiveMessage)->forceFill([
        'hotel_id' => $hotel->id, 'guest_id' => $guest->id, 'reservation_id' => $reservation->id, 'stay_id' => $stay->id,
        'recommendation_id' => $recommendation->id, 'trigger' => 'recommendation_approved', 'event_key' => "recommendation:{$recommendation->id}",
        'status' => 'scheduled', 'due_at' => now(), 'valid_until' => now()->addDay(),
    ]))->save();

    app(Subscriptions::class)->moveToFree($hotel->hotelGroup->subscription, 'trial_ended');

    $result = app(ProactiveGuardrails::class)->check($row->fresh(), now());

    expect($result->sends())->toBeFalse()
        ->and($result->reason)->toBe(ProactiveSkipReason::NOT_IN_PLAN);
});
