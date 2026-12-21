<?php

use App\Enums\BookingStatus;
use App\Enums\ChargeModel;
use App\Models\Booking;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
| Attendance is recorded from the booking's own day, in hotel time (spec 046,
| FR-012, FR-013). It is 22:30 UTC on 5 October, already 01:30 on the 6th in
| Riyadh.
*/
beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    $this->travelTo('2026-10-05 22:30:00');
});

function abMark($test, $hotel, Booking $booking, array $payload)
{
    return fdPost($test, adminOfHotel($hotel), "/api/booking/{$booking->id}/status", $payload);
}

it('refuses attendance and no-show before the booking date', function (string $status) {
    $hotel = avHotel('Asia/Riyadh');
    $booking = abBook($hotel, abActivity($hotel), '2026-10-07');

    abMark($this, $hotel, $booking, ['status' => $status])
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, '2026-10-07'));

    expect($booking->fresh()->status)->toBe(BookingStatus::PENDING);
})->with(['realised', 'no_show']);

it('accepts both on the hotel\'s own day', function (string $status) {
    $hotel = avHotel('Asia/Riyadh');
    $booking = abBook($hotel, abActivity($hotel), '2026-10-06');

    abMark($this, $hotel, $booking, ['status' => $status])->assertOk()->assertJsonPath('body.status', $status);
})->with(['realised', 'no_show']);

it('refuses an attendance time in the future or before the booking date', function (string $at) {
    $hotel = avHotel('Asia/Riyadh');
    $booking = abBook($hotel, abActivity($hotel), '2026-10-06');

    abMark($this, $hotel, $booking, ['status' => 'realised', 'realised_at' => $at])->assertStatus(422);

    expect($booking->fresh()->status)->toBe(BookingStatus::PENDING);
})->with(['later today' => '2026-10-06 09:00', 'the day before' => '2026-10-05 23:00']);

it('reads an attendance time without an offset as hotel time', function () {
    $hotel = avHotel('Asia/Riyadh');
    $booking = abBook($hotel, abActivity($hotel), '2026-10-06');

    abMark($this, $hotel, $booking, ['status' => 'realised', 'realised_at' => '2026-10-06 00:30'])->assertOk();
    expect($booking->fresh()->realised_at->utc()->format('Y-m-d H:i'))->toBe('2026-10-05 21:30');

    $other = abBook($hotel, abActivity($hotel), '2026-10-06');
    abMark($this, $hotel, $other, ['status' => 'realised', 'realised_at' => '2026-10-05T21:45:00Z'])->assertOk();
    expect($other->fresh()->realised_at->utc()->format('Y-m-d H:i'))->toBe('2026-10-05 21:45');
});

it('has no date to check on a booking without one', function () {
    $hotel = avHotel('Asia/Riyadh');
    $booking = app(BookingService::class)->create([
        'hotel_id' => $hotel->id, 'guest_id' => abGuest($hotel)->id, 'item_name' => 'Private dinner',
        'charge_model' => ChargeModel::PAY_ON_SITE->value, 'origin' => 'staff',
    ]);

    abMark($this, $hotel, $booking, ['status' => 'realised'])->assertOk();
});
