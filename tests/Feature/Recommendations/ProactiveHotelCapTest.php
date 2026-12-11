<?php

use App\Enums\MeterFeature;
use App\Enums\ProactiveMessageStatus;
use App\Enums\ProactiveSkipReason;
use App\Enums\ProactiveTrigger;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\ProactiveMessage;
use App\Services\Concierge\DailyAiMessageCap;
use App\Services\Metering\MeteringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/*
| Spec 039, FR-018: at the hotel's daily AI message cap, proactive messages
| wait for the next local day, with a reason of their own (quickstart Q10).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    rapPitchingOn();
    Notification::fake();
    // 07:05 UTC is 10:05 at a hotel in Riyadh (UTC+3), when first-morning messages are due.
    $this->travelTo(Carbon::parse('2026-10-10 07:05:00', 'UTC'));
});

/** @return array{0: Guest, 1: Hotel} */
function phcGuest(?int $cap): array
{
    $hotel = rapProactiveOn(rapHotel());

    if ($cap !== null) {
        $settings = (array) $hotel->settings;
        $settings['ai_concierge']['daily_message_cap'] = $cap;
        $hotel->forceFill(['settings' => $settings])->save();
    }

    [$guest, $reservation] = rapInHouseStay($hotel);
    rapRecommendation($reservation, rapActivity($hotel, 'Snorkeling'), 'approved');
    rapInbound($guest, now()->subHours(2));

    return [$guest, $hotel->fresh()];
}

function phcFirstMorning(Guest $guest): ProactiveMessage
{
    return rapProactiveRows($guest)->firstWhere('trigger', ProactiveTrigger::FIRST_MORNING)->refresh();
}

it('holds proactive messages back at the hotel cap, with its own reason', function () {
    $whatsApp = gsFakeWhatsApp();
    [$guest, $hotel] = phcGuest(1);
    app(MeteringService::class)->recordForHotel($hotel, MeterFeature::PROACTIVE_MESSAGES_SENT, idempotencyKey: 'earlier-today');

    rapSweep();

    $row = phcFirstMorning($guest);

    expect($row->status)->toBeIn([ProactiveMessageStatus::SCHEDULED, ProactiveMessageStatus::SKIPPED])
        ->and($row->reason)->toBe(ProactiveSkipReason::HOTEL_DAILY_CAP)
        ->and($row->reason)->not->toBe(ProactiveSkipReason::DAILY_CAP)
        ->and($whatsApp->sent)->toBe([]);
});

it('counts a proactive send toward the hotel cap', function () {
    gsFakeWhatsApp();
    [$guest, $hotel] = phcGuest(5);

    rapSweep();

    expect(phcFirstMorning($guest)->status)->toBe(ProactiveMessageStatus::SENT)
        ->and(app(DailyAiMessageCap::class)->used($hotel))->toBe(1);
});
