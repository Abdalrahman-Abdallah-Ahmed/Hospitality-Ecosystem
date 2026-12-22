<?php

use App\Models\Activity;
use App\Models\Booking;
use App\Models\BookingUpdate;
use App\Services\ActivityBookings;
use App\Services\BookingService;
use App\Support\Activities\ActivityImpact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| The bookings an activity change leaves without a place (spec 048, FR-027 to
| FR-029). Monday 5 October 2026, 08:00.
*/

uses(RefreshDatabase::class);

const AI_EVERY_DAY = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2026-10-05 08:00:00');
});

function aiHours(string $start, string $end, array $closed = []): array
{
    return collect(AI_EVERY_DAY)->diff($closed)->mapWithKeys(fn (string $day) => [$day => [['start' => $start, 'end' => $end]]])->all();
}

function aiChange(Activity $activity, array $changes): ?ActivityImpact
{
    $activity->update($changes);

    return app(ActivityBookings::class)->noLongerFitting($activity);
}

/** @return list<string> */
function aiRefs(iterable $bookings): array
{
    return collect($bookings)->pluck('reference')->sort()->values()->all();
}

it('lists every upcoming live booking when the activity is deactivated or deleted', function (string $how) {
    $hotel = avHotel();
    $activity = abActivity($hotel);
    $service = app(BookingService::class);
    $pending = abBook($hotel, $activity, '2026-10-06');
    $confirmed = $service->confirm(abBook($hotel, $activity, '2026-10-20'));
    $undated = tap(abBook($hotel, $activity, '2026-10-06'), fn (Booking $b) => $b->forceFill(['scheduled_date' => null, 'last_date' => null, 'scheduled_for' => null])->save());
    $service->cancel(abBook($hotel, $activity, '2026-10-06'), 'Changed plans');
    $service->realise(abBook($hotel, $activity, '2026-10-05'));
    abBook($hotel, $activity, '2026-10-01', 1, ['from_import' => true]);
    abBook($hotel, abActivity($hotel, ['name' => 'Another']), '2026-10-06');
    $before = Booking::orderBy('id')->get()->toArray();
    $updates = BookingUpdate::count();

    if ($how === 'deleted') {
        $activity->delete();
        $impact = app(ActivityBookings::class)->noLongerFitting($activity);
    } else {
        $impact = aiChange($activity, ['is_active' => false]);
    }

    expect(aiRefs($impact->closed))->toBe(aiRefs([$pending, $confirmed, $undated]))
        ->and($impact->overCapacity)->toBe([])
        ->and($impact->count())->toBe(3)
        // Only a warning.
        ->and(Booking::orderBy('id')->get()->toArray())->toBe($before)
        ->and(BookingUpdate::count())->toBe($updates);
})->with(['deactivated', 'deleted']);

it('lists only the bookings on the days it no longer runs', function (array $change, array $dates) {
    $hotel = avHotel();
    $activity = abActivity($hotel);

    foreach (['2026-10-06', '2026-10-07', '2026-10-08'] as $date) { // Tuesday to Thursday
        abBook($hotel, $activity, $date);
    }

    expect(aiChange($activity, $change)->closed->map(fn (Booking $b) => $b->scheduled_date->toDateString())->all())->toBe($dates);
})->with([
    'a closure' => [['unavailable_periods' => [['start_date' => '2026-10-07', 'end_date' => '2026-10-07', 'reason' => 'Repairs']]], ['2026-10-07']],
    'a later season' => [['available_from' => '2026-10-08'], ['2026-10-06', '2026-10-07']],
    'an earlier end' => [['available_until' => '2026-10-07'], ['2026-10-08']],
    'a weekday' => [['operating_hours' => aiHours('08:00', '18:00', ['tuesday'])], ['2026-10-06']],
    'nothing closed' => [['available_until' => '2026-12-31'], []],
]);

it('lists bookings that start outside the new hours', function () {
    $hotel = avHotel();
    $activity = abActivity($hotel, ['operating_hours' => aiHours('08:00', '18:00')]);
    abBook($hotel, $activity, '2026-10-06 10:00');
    $late = abBook($hotel, $activity, '2026-10-06 17:00');

    expect(aiRefs(aiChange($activity, ['operating_hours' => aiHours('08:00', '16:00')])->closed))->toBe([$late->reference]);
});

it('looks at every day a longer activity covers, from today on', function () {
    $hotel = avHotel();
    $activity = abActivity($hotel, ['duration_days' => 3]);
    $crossing = abBook($hotel, $activity, '2026-10-06'); // 6th to 8th
    abBook($hotel, $activity, '2026-10-09');
    $this->travelTo('2026-10-07 08:00:00');

    expect(aiRefs(aiChange($activity, ['unavailable_periods' => [['start_date' => '2026-10-08', 'end_date' => '2026-10-08']]])->closed))->toBe([$crossing->reference])
        ->and(aiChange($activity, ['unavailable_periods' => [['start_date' => '2026-10-06', 'end_date' => '2026-10-06']]])->count())->toBe(0);
});

it('shows each day a capacity cut leaves over, by how much, with all of that day\'s bookings', function () {
    $hotel = avHotel();
    $activity = abActivity($hotel, ['daily_capacity' => 10]);
    $over = [abBook($hotel, $activity, '2026-10-07', 5), abBook($hotel, $activity, '2026-10-07', 3)];
    abBook($hotel, $activity, '2026-10-08', 5);

    $impact = aiChange($activity, ['daily_capacity' => 5]);

    expect($impact->closed)->toBeEmpty()
        ->and($impact->overCapacity)->toHaveCount(1)
        ->and($impact->overCapacity[0])->toMatchArray(['date' => '2026-10-07', 'capacity' => 5, 'booked' => 8])
        ->and(aiRefs($impact->overCapacity[0]['bookings']))->toBe(aiRefs($over))
        ->and($impact->count())->toBe(2);
});

it('counts a booking hit twice once', function () {
    $hotel = avHotel();
    $activity = abActivity($hotel, ['duration_days' => 2, 'daily_capacity' => 10]);
    abBook($hotel, $activity, '2026-10-07', 5);

    $impact = aiChange($activity, ['daily_capacity' => 3, 'is_active' => false]);

    expect($impact->closed)->toHaveCount(1)
        ->and($impact->overCapacity)->toHaveCount(2)
        ->and($impact->count())->toBe(1);
});

it('says nothing about a change that cannot take a place away', function (array $change) {
    $hotel = avHotel();
    $activity = abActivity($hotel, ['daily_capacity' => 2]);
    // Staff put this day over on purpose.
    abBook($hotel, $activity, '2026-10-07', 1);
    abBook($hotel, $activity, '2026-10-07', 2, ['capacity_override' => true]);

    expect(aiChange($activity, $change))->toBeNull();
})->with([
    'another name' => [['name' => 'Kayak']],
    'more places' => [['daily_capacity' => 3]],
    'no limit' => [['daily_capacity' => null]],
    'the same values' => [['daily_capacity' => 2, 'is_active' => true]],
]);

it('treats a first limit as a cut', function () {
    $hotel = avHotel();
    $activity = abActivity($hotel);
    abBook($hotel, $activity, '2026-10-07', 6);

    expect(aiChange($activity, ['daily_capacity' => 4])->overCapacity[0]['booked'])->toBe(6);
});
