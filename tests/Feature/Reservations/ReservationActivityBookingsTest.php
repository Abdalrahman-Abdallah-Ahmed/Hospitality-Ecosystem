<?php

use App\Enums\BookingEndCause;
use App\Enums\BookingStatus;
use App\Enums\CancellationResolution;
use App\Models\Booking;
use App\Models\EventLog;
use App\Models\Guest;
use App\Models\Reservation;
use App\Models\Stay;
use App\Models\Task;
use App\Services\ActivityAvailabilityService;
use App\Services\BookingCancellationService;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

/*
| Ending a reservation frees the places its guest will not use (spec 046,
| User Story 2). Monday 5 October 2026; the reservation runs to the 9th.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    $this->travelTo('2026-10-05 09:00:00');
});

function rbCancel($test, Reservation $reservation)
{
    return abPatch($test, adminOfHotel($reservation->hotel), "/api/reservation/{$reservation->id}", ['status' => 'cancelled']);
}

function rbPost($test, Reservation $reservation, string $action)
{
    return fdPost($test, adminOfHotel($reservation->hotel), "/api/reservation/{$reservation->id}/{$action}");
}

function rbStatus(Booking $booking): string
{
    return $booking->fresh()->status->value;
}

/** @return list<string> */
function rbReferences($response, string $list): array
{
    return collect($response->json("body.activity_bookings.{$list}"))->pluck('reference')->sort()->values()->all();
}

function rbUndated(Reservation $reservation): Booking
{
    return app(BookingService::class)->create([
        'hotel_id' => $reservation->hotel_id, 'guest_id' => $reservation->guest_id, 'reservation_id' => $reservation->id,
        'item_name' => 'Private dinner', 'charge_model' => 'pay_on_site', 'origin' => 'staff',
    ]);
}

it('cancels the upcoming bookings of a cancelled reservation, keeps prepaid ones, and frees the places', function () {
    [, $reservation, $activity] = rbSetup();
    $upcoming = rbBook($reservation, $activity, 2);
    $prepaid = rbBook($reservation, $activity, 2, ['charge_model' => 'prepaid']);

    $response = rbCancel($this, $reservation)->assertOk();

    expect(rbReferences($response, 'cancelled'))->toBe([$upcoming->reference])
        ->and(rbReferences($response, 'kept_prepaid'))->toBe([$prepaid->reference])
        ->and($response->json('body.activity_bookings.needs_attention'))->toBe([])
        ->and(array_keys($response->json('body.activity_bookings.cancelled.0')))
        ->toBe(['id', 'reference', 'item_name', 'scheduled_date', 'scheduled_time', 'pax', 'status', 'charge_model'])
        ->and($upcoming->fresh())
        ->status->toBe(BookingStatus::CANCELLED)
        ->cancellation_cause->toBe(BookingEndCause::RESERVATION_CANCELLED)
        ->cancellation_reason->toContain($reservation->reservation_id)
        ->and(rbStatus($prepaid))->toBe('pending')
        ->and(app(ActivityAvailabilityService::class)->day($activity, '2026-10-07')->remaining)->toBe(8);
});

it('covers bookings linked only through a stay and ones with no date, and nothing else', function () {
    [, $reservation, $activity] = rbSetup();
    $throughStay = rbBook($reservation, $activity, 2, ['reservation_id' => null, 'stay_id' => fdStays($reservation)[0]->id]);
    $undated = rbUndated($reservation);
    $unlinked = rbBook($reservation, $activity, 2, ['reservation_id' => null]);
    $yesterdays = rbBook($reservation, $activity, 0);
    $attended = rbBook($reservation, $activity, 0);
    app(BookingService::class)->realise($attended);
    $withdrawn = rbBook($reservation, $activity, 2);
    app(BookingService::class)->cancel($withdrawn, 'Changed plans');

    $this->travelTo('2026-10-06 09:00:00');
    $response = rbCancel($this, $reservation)->assertOk();

    expect(rbReferences($response, 'cancelled'))->toBe(collect([$throughStay->reference, $undated->reference])->sort()->values()->all())
        ->and(rbStatus($unlinked))->toBe('pending')
        ->and(rbStatus($yesterdays))->toBe('pending')
        ->and(rbStatus($attended))->toBe('realised')
        ->and($withdrawn->fresh())->cancellation_reason->toBe('Changed plans')->cancellation_cause->toBeNull();
});

it('frees a multi-day activity already under way when the guest never arrived', function () {
    [$hotel, $reservation] = rbSetup();
    $booking = rbBook($reservation, abActivity($hotel, ['name' => 'Desert tour', 'duration_days' => 3]), 0);

    $this->travelTo('2026-10-06 09:00:00');
    $response = rbPost($this, $reservation, 'no-show')->assertOk();

    expect(rbReferences($response, 'cancelled'))->toBe([$booking->reference])
        ->and($booking->fresh()->cancellation_cause)->toBe(BookingEndCause::RESERVATION_NO_SHOW);
});

it('changes nothing for one of several no-show rooms, then acts with the last', function () {
    [$hotel, $reservation, $activity] = rbSetup(2);
    $booking = rbBook($reservation, $activity, 1);
    [$first, $second] = fdStays($reservation);
    $admin = adminOfHotel($hotel);

    $response = fdPost($this, $admin, "/api/stays/{$first->id}/no-show")->assertOk();
    expect($response->json('body.activity_bookings.cancelled'))->toBe([])->and(rbStatus($booking))->toBe('pending');

    $response = fdPost($this, $admin, "/api/stays/{$second->id}/no-show")->assertOk();
    expect(rbReferences($response, 'cancelled'))->toBe([$booking->reference])->and(rbStatus($booking))->toBe('cancelled');
});

it('cancels what starts after an early check-out, only with the last room', function () {
    [$hotel, $reservation, $activity] = rbSetup(2);
    rbPost($this, $reservation, 'check-in')->assertOk();
    $today = rbBook($reservation, $activity, 0);
    $underWay = rbBook($reservation, abActivity($hotel, ['name' => 'Desert tour', 'duration_days' => 3]), 0);
    $tomorrow = rbBook($reservation, $activity, 1);
    $prepaid = rbBook($reservation, $activity, 1, ['charge_model' => 'prepaid']);
    $undated = rbUndated($reservation);
    [$first, $second] = fdStays($reservation);
    $admin = adminOfHotel($hotel);
    $this->travelTo('2026-10-05 11:00:00');

    $response = fdPost($this, $admin, "/api/stays/{$first->id}/check-out")->assertOk();
    expect($response->json('body.activity_bookings.cancelled'))->toBe([]);

    $response = fdPost($this, $admin, "/api/stays/{$second->id}/check-out")->assertOk();
    expect(rbReferences($response, 'cancelled'))->toBe([$tomorrow->reference])
        ->and(rbReferences($response, 'kept_prepaid'))->toBe([$prepaid->reference])
        ->and($tomorrow->fresh()->cancellation_cause)->toBe(BookingEndCause::EARLY_CHECK_OUT)
        ->and(array_map(rbStatus(...), [$today, $underWay, $undated, $prepaid]))->toBe(['pending', 'pending', 'pending', 'pending']);
});

it('leaves bookings alone when the guest checks out on the planned day', function () {
    [, $reservation, $activity] = rbSetup();
    rbPost($this, $reservation, 'check-in')->assertOk();
    $later = rbBook($reservation, $activity, 6);

    $this->travelTo('2026-10-09 10:00:00');
    $response = rbPost($this, $reservation, 'check-out')->assertOk();

    expect($response->json('body.activity_bookings.cancelled'))->toBe([])->and(rbStatus($later))->toBe('pending');
});

it('follows the deprecated check-out by status edit too', function () {
    [$hotel, $reservation, $activity] = rbSetup();
    rbPost($this, $reservation, 'check-in')->assertOk();
    $tomorrow = rbBook($reservation, $activity, 1);
    $this->travelTo('2026-10-05 11:00:00');

    $response = abPatch($this, adminOfHotel($hotel), "/api/reservation/{$reservation->id}", ['status' => 'checked_out'])->assertOk();

    expect(rbReferences($response, 'cancelled'))->toBe([$tomorrow->reference])->and(rbStatus($tomorrow))->toBe('cancelled');
});

it('treats deleting a reservation like cancelling it', function () {
    [$hotel, $reservation, $activity] = rbSetup();
    $direct = rbBook($reservation, $activity, 1);
    $throughStay = rbBook($reservation, $activity, 1, ['reservation_id' => null, 'stay_id' => fdStays($reservation)[0]->id]);

    $response = $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs(adminOfHotel($hotel), 'sanctum')
        ->deleteJson("/api/reservation/{$reservation->id}")->assertOk();

    expect(rbReferences($response, 'cancelled'))->toHaveCount(2)
        ->and($direct->fresh()->cancellation_cause)->toBe(BookingEndCause::RESERVATION_DELETED)
        ->and(rbStatus($throughStay))->toBe('cancelled');
});

it('answers the guest\'s open cancellation request', function () {
    [, $reservation, $activity] = rbSetup();
    $booking = rbBook($reservation, $activity, 1);
    app(BookingCancellationService::class)->request($booking, Guest::withoutGlobalScope('hotel')->find($reservation->guest_id), 'Tired');

    rbCancel($this, $reservation)->assertOk();

    expect(Task::withoutGlobalScope('hotel')->where('booking_id', $booking->id)->sole()->resolution)->toBe(CancellationResolution::APPROVED);
});

it('lists what a no-show or cancellation took when it is undone, without changing it', function (string $end) {
    [$hotel, $reservation, $activity] = rbSetup();
    $booking = rbBook($reservation, $activity, 1);
    $byHand = rbBook($reservation, $activity, 1);
    app(BookingService::class)->cancel($byHand, 'Changed plans');

    if ($end === 'no-show') {
        rbPost($this, $reservation, 'no-show')->assertOk();
        $response = rbPost($this, $reservation, 'undo-no-show')->assertOk();
    } else {
        rbCancel($this, $reservation)->assertOk();
        $response = abPatch($this, adminOfHotel($hotel), "/api/reservation/{$reservation->id}", ['status' => 'confirmed'])->assertOk();
    }

    expect(rbReferences($response, 'needs_attention'))->toBe([$booking->reference])
        ->and($response->json('body.activity_bookings.cancelled'))->toBe([])
        ->and(rbStatus($booking))->toBe('cancelled');
})->with(['no-show', 'cancel']);

it('lists live bookings left outside new dates, without changing them', function () {
    [$hotel, $reservation, $activity] = rbSetup();
    $inside = rbBook($reservation, $activity, 1);
    $outside = rbBook($reservation, $activity, 4);

    $response = abPatch($this, adminOfHotel($hotel), "/api/reservation/{$reservation->id}", ['departure_date' => '2026-10-07'])->assertOk();

    expect(rbReferences($response, 'needs_attention'))->toBe([$outside->reference])
        ->and(rbStatus($outside))->toBe('pending')
        ->and(rbStatus($inside))->toBe('pending');
});

it('says nothing about bookings on an edit that does not concern them', function () {
    [$hotel, $reservation, $activity] = rbSetup();
    rbBook($reservation, $activity, 1);

    abPatch($this, adminOfHotel($hotel), "/api/reservation/{$reservation->id}", ['special_requests' => 'Late arrival'])
        ->assertOk()->assertJsonMissingPath('body.activity_bookings');
});

it('changes no booking when the reservation change fails', function () {
    [, $reservation, $activity] = rbSetup();
    $booking = rbBook($reservation, $activity, 1);
    // The stays are updated last: failing there must undo the bookings too.
    Event::listen('eloquent.updating: '.Stay::class, fn () => throw new RuntimeException('Stay could not be saved.'));

    rbCancel($this, $reservation);

    expect($reservation->fresh()->status->value)->toBe('confirmed')->and(rbStatus($booking))->toBe('pending');
});

it('records who ended the booking and why', function () {
    [$hotel, $reservation, $activity] = rbSetup();
    $booking = rbBook($reservation, $activity, 1);

    rbCancel($this, $reservation)->assertOk();

    $event = EventLog::where('subject_id', $booking->id)->where('event_type', 'booking.cancelled')->sole();
    expect($event->actor_id)->toBe(adminOfHotel($hotel)->id)
        ->and(json_encode($event->changes))->toContain('reservation_cancelled')->toContain($reservation->reservation_id);
});

it('reports both parts of an edit that changes the dates and checks out', function () {
    [$hotel, $reservation, $activity] = rbSetup();
    rbPost($this, $reservation, 'check-in')->assertOk();
    $prepaid = rbBook($reservation, $activity, 3, ['charge_model' => 'prepaid']);
    $this->travelTo('2026-10-05 11:00:00');

    $response = abPatch($this, adminOfHotel($hotel), "/api/reservation/{$reservation->id}", ['status' => 'checked_out', 'departure_date' => '2026-10-07'])->assertOk();

    expect(rbReferences($response, 'needs_attention'))->toBe([$prepaid->reference])
        ->and(rbReferences($response, 'kept_prepaid'))->toBe([$prepaid->reference]);
});
