<?php

use App\Enums\ProactiveMessageStatus;
use App\Enums\ProactiveSkipReason;
use App\Jobs\SendProactiveMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
| Spec 035, US2: a hotel-started WhatsApp message is paid from credits; with
| none left it is not sent.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Sleep::fake();
});

/** A scheduled pitch, recorded but not yet sent. */
function pcScheduled(): array
{
    rapPitchingOn();
    test()->travelTo(Carbon::parse('2026-10-10 07:05:00', 'UTC'));

    $hotel = rapProactiveOn(rapHotel(), ['triggers' => ['mid_stay' => false, 'recommendation_approved' => false, 'upcoming_activity' => false]]);
    [$guest, $reservation] = rapInHouseStay($hotel);
    rapRecommendation($reservation, abActivity($hotel, ['name' => 'Snorkeling', 'description' => 'Reef trip.']), 'approved');
    rapInbound($guest, now()->subHours(2));

    $queue = app('queue');
    Queue::fake();
    rapSweep();
    Queue::swap($queue);

    return [$guest, $hotel, rapProactiveRows($guest)->sole()];
}

it('skips a proactive message with credits_exhausted at 0 credits', function () {
    $whatsApp = gsFakeWhatsApp();
    [, $hotel, $row] = pcScheduled();
    crDrain($hotel->hotelGroup);

    Bus::dispatchSync(new SendProactiveMessageJob($row->id));

    expect($row->fresh()->status)->toBe(ProactiveMessageStatus::SKIPPED)
        ->and($row->fresh()->reason)->toBe(ProactiveSkipReason::CREDITS_EXHAUSTED)
        ->and($whatsApp->sent)->toBe([]);
});

it('sends with credits and debits the outbound rate', function () {
    crRates(['whatsapp_outbound' => 2]);
    gsFakeWhatsApp();
    [, $hotel, $row] = pcScheduled();
    $before = crAvailable($hotel->hotelGroup);

    Bus::dispatchSync(new SendProactiveMessageJob($row->id));

    expect($row->fresh()->status)->toBe(ProactiveMessageStatus::SENT)
        ->and(crAvailable($hotel->hotelGroup))->toBe($before - 2);
});
