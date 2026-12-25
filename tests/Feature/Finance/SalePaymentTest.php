<?php

use App\Enums\Permission;
use App\Models\Sale;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'features.sales' => true]);
});

it('records the full payment of a booking as one sale and changes nothing on the booking', function (string $status) {
    [$hotel, $type, $rooms] = fdHotel(1);
    $stay = slStay($hotel, $type, $rooms[0], now()->subDay()->toDateTimeString());
    $booking = slBooking($hotel, ['status' => $status, 'guest_id' => $stay->guest_id, 'stay_id' => $stay->id, 'currency' => 'EUR']);
    $before = $booking->getAttributes();

    fdPost($this, adminOfHotel($hotel), "/api/booking/{$booking->id}/pay")
        ->assertCreated()
        ->assertJsonPath('body.item', $booking->item_name)
        ->assertJsonPath('body.category', 'activities')
        ->assertJsonPath('body.amount', '60.00')
        ->assertJsonPath('body.currency', 'EUR')
        ->assertJsonPath('body.source', 'booking')
        ->assertJsonPath('body.guest.id', $stay->guest_id)
        ->assertJsonPath('body.room.room_number', $rooms[0]->room_number)
        ->assertJsonPath('body.booking.id', $booking->id);

    expect($booking->fresh()->getAttributes())->toEqual($before);
})->with(['confirmed', 'realised', 'no_show']);

it('takes another amount and time when staff enter them', function () {
    $hotel = avHotel('Asia/Riyadh');
    $booking = slBooking($hotel);

    fdPost($this, adminOfHotel($hotel), "/api/booking/{$booking->id}/pay", ['amount' => 45.5, 'sold_at' => '2026-09-10 15:00'])
        ->assertCreated()
        ->assertJsonPath('body.amount', '45.50')
        ->assertJsonPath('body.sold_at', '2026-09-10T12:00:00.000000Z');

    expect($booking->fresh()->expected_value)->toBe('60.00');
});

it('asks for the amount when the booking has no price', function () {
    $hotel = avHotel();
    $booking = slBooking($hotel, ['expected_value' => null]);
    $booking->forceFill(['expected_value' => null])->saveQuietly();

    fdPost($this, adminOfHotel($hotel), "/api/booking/{$booking->id}/pay")->assertUnprocessable()->assertJsonValidationErrors('amount');
    fdPost($this, adminOfHotel($hotel), "/api/booking/{$booking->id}/pay", ['amount' => 20])->assertCreated();
});

it('refuses to pay a booking that takes no payment', function (array $attributes) {
    $hotel = avHotel();
    $booking = slBooking($hotel, $attributes);

    fdPost($this, adminOfHotel($hotel), "/api/booking/{$booking->id}/pay", ['amount' => 60])->assertUnprocessable();

    expect(Sale::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'pending' => [['status' => 'pending']],
    'cancelled' => [['status' => 'cancelled']],
    'included' => [['charge_model' => 'included']],
]);

it('refuses to pay a booking twice', function () {
    $hotel = avHotel();
    $booking = slBooking($hotel);
    $admin = adminOfHotel($hotel);

    fdPost($this, $admin, "/api/booking/{$booking->id}/pay")->assertCreated();
    fdPost($this, $admin, "/api/booking/{$booking->id}/pay")->assertConflict()->assertJsonPath('message', 'This booking cannot be paid: it is already paid.');

    expect(Sale::withoutGlobalScopes()->count())->toBe(1);
});

it('needs to see the booking to pay it', function () {
    $hotel = avHotel();
    $booking = slBooking($hotel);

    fdPost($this, fdEmployee($hotel, [Permission::SALES_ADD]), "/api/booking/{$booking->id}/pay")->assertForbidden();
});

it('says whether a booking is paid, and names the sale only to those who may see sales', function () {
    $hotel = avHotel();
    $booking = slBooking($hotel);
    $seesSales = fdEmployee($hotel, [Permission::BOOKINGS_VIEW, Permission::SALES_VIEW]);
    $seesBookings = fdEmployee($hotel, [Permission::BOOKINGS_VIEW]);

    fdGet($this, $seesSales, "/api/booking/{$booking->id}")
        ->assertJsonPath('body.paid', false)->assertJsonPath('body.can_be_paid', true)->assertJsonPath('body.sale_id', null);

    $sale = makeSale($hotel, ['booking_id' => $booking->id]);

    foreach (["/api/booking/{$booking->id}" => 'body', '/api/booking' => 'body.data.0'] as $uri => $path) {
        fdGet($this, $seesSales, $uri)->assertJsonPath("{$path}.paid", true)->assertJsonPath("{$path}.can_be_paid", false)->assertJsonPath("{$path}.sale_id", $sale->id);
        fdGet($this, $seesBookings, $uri)->assertJsonPath("{$path}.paid", true)->assertJsonMissingPath("{$path}.sale_id");
    }
});

it('keeps the payment when a paid booking is cancelled', function () {
    $hotel = avHotel();
    $booking = slBooking($hotel);
    $sale = makeSale($hotel, ['booking_id' => $booking->id]);

    app(BookingService::class)->cancel($booking, 'Changed plans');

    fdGet($this, adminOfHotel($hotel), "/api/booking/{$booking->id}")
        ->assertJsonPath('body.status', 'cancelled')->assertJsonPath('body.paid', true)->assertJsonPath('body.can_be_paid', false);
    expect($sale->fresh()->voided_at)->toBeNull();
});

it('reads the payments of a booking list in one query', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $count = function () use ($admin) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        fdGet($this, $admin, '/api/booking')->assertOk();

        return count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'from "sales"')));
    };

    slBooking($hotel);
    $one = $count();
    foreach (range(1, 4) as $_) {
        makeSale($hotel, ['booking_id' => slBooking($hotel)->id]);
    }

    expect($one)->toBe(1)->and($count())->toBe(1);
});
