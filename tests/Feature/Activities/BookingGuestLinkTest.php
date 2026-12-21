<?php

use App\Enums\BookingOrigin;
use App\Enums\ReservationStatus;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\Stay;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// A booking is linked only to a reservation or stay its guest is part of (spec 046, B8).
beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    $this->travelTo('2026-10-05 09:00:00');
});

/**
 * @return array{0: Hotel, 1: Reservation, 2: Guest, 3: Activity}
 */
function abLinkSetup(): array
{
    [$hotel, $type, $rooms] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [$rooms[0]->id]);

    return [$hotel, $reservation, Guest::withoutGlobalScope('hotel')->find($reservation->guest_id), abActivity($hotel)];
}

function abLinkBooking($test, $hotel, $activity, string $guestId, array $links)
{
    return fdPost($test, adminOfHotel($hotel), '/api/booking', [
        'guest_id' => $guestId, 'activity_id' => $activity->id, 'scheduled_date' => '2026-10-06',
        'charge_model' => 'pay_on_site', ...$links,
    ]);
}

it('refuses another guest\'s reservation or stay on a new booking', function (string $link) {
    [$hotel, $reservation, , $activity] = abLinkSetup();
    $stranger = abGuest($hotel);
    $id = $link === 'stay_id' ? fdStays($reservation)[0]->id : $reservation->id;

    abLinkBooking($this, $hotel, $activity, $stranger->id, [$link => $id])
        ->assertStatus(422)
        ->assertJsonPath('message', 'This guest is not part of the selected reservation.');

    expect(Booking::withoutGlobalScope('hotel')->count())->toBe(0);
})->with(['reservation_id', 'stay_id']);

it('accepts the primary guest, a companion and the guest of a stay', function () {
    [$hotel, $reservation, $primary, $activity] = abLinkSetup();
    [$companion, $roomGuest] = [abGuest($hotel), abGuest($hotel)];
    ReservationGuest::create(['hotel_id' => $hotel->id, 'reservation_id' => $reservation->id, 'guest_id' => $companion->id, 'is_primary' => false]);
    Stay::withoutGlobalScope('hotel')->where('reservation_id', $reservation->id)->update(['guest_id' => $roomGuest->id]);

    foreach ([$primary, $companion, $roomGuest] as $guest) {
        abLinkBooking($this, $hotel, $activity, $guest->id, ['reservation_id' => $reservation->id])
            ->assertCreated()
            ->assertJsonPath('body.reservation_id', $reservation->id);
    }
});

it('never guesses a link staff did not choose', function () {
    [$hotel, , $guest, $activity] = abLinkSetup();

    abLinkBooking($this, $hotel, $activity, $guest->id, [])
        ->assertCreated()
        ->assertJsonPath('body.reservation_id', null)
        ->assertJsonPath('body.stay_id', null);
});

it('refuses another guest\'s reservation or stay on an edit, and keeps the booking as it was', function (string $link) {
    [$hotel, $reservation, , $activity] = abLinkSetup();
    $booking = abBook($hotel, $activity, '2026-10-06');
    $id = $link === 'stay_id' ? fdStays($reservation)[0]->id : $reservation->id;

    abPatch($this, adminOfHotel($hotel), "/api/booking/{$booking->id}", [$link => $id, 'pax' => 3])->assertStatus(422);

    expect($booking->fresh())->reservation_id->toBeNull()->pax->toBe(1);
})->with(['reservation_id', 'stay_id']);

it('still lets notes change on a booking linked wrongly before', function () {
    [$hotel, $reservation, , $activity] = abLinkSetup();
    $booking = abBook($hotel, $activity, '2026-10-06');
    $booking->forceFill(['reservation_id' => $reservation->id])->save();

    abPatch($this, adminOfHotel($hotel), "/api/booking/{$booking->id}", ['notes' => 'Vegetarian'])
        ->assertOk()->assertJsonPath('body.notes', 'Vegetarian');
});

it('refuses a cancelled or no-show reservation, on a new booking and an edit', function (string $status) {
    [$hotel, $reservation, $guest, $activity] = abLinkSetup();
    $reservation->forceFill(['status' => ReservationStatus::from($status)])->save();

    abLinkBooking($this, $hotel, $activity, $guest->id, ['reservation_id' => $reservation->id])->assertStatus(422);

    $booking = abBook($hotel, $activity, '2026-10-06', 1, ['guest_id' => $guest->id]);
    abPatch($this, adminOfHotel($hotel), "/api/booking/{$booking->id}", ['reservation_id' => $reservation->id])->assertStatus(422);

    expect($booking->fresh()->reservation_id)->toBeNull();
})->with(['cancelled', 'no_show']);

it('lets the import record a booking of a cancelled reservation', function () {
    [$hotel, $reservation, $guest, $activity] = abLinkSetup();
    $reservation->forceFill(['status' => ReservationStatus::CANCELLED])->save();

    $booking = app(BookingService::class)->create([
        'hotel_id' => $hotel->id, 'guest_id' => $guest->id, 'reservation_id' => $reservation->id,
        'activity_id' => $activity->id, 'item_name' => $activity->name, 'scheduled_date' => '2026-09-01',
        'charge_model' => 'folio', 'origin' => BookingOrigin::IMPORT->value, 'status' => 'cancelled', 'from_import' => true,
    ]);

    expect($booking->fresh()->reservation_id)->toBe($reservation->id);
});
