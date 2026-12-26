<?php

use App\Enums\Permission;
use App\Enums\ReservationRoomStatus;
use App\Enums\ReservationStatus;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\Sale;
use App\Models\User;
use App\Support\Reservations\ReservationCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** @return array{0: Hotel, 1: User, 2: Reservation} */
function rpSetup(array $attributes = [], string $timezone = 'UTC'): array
{
    [$hotel, $type] = fdHotel(1, $timezone);
    // Beside USD, for the tests that use a second currency.
    $hotel->update(['accepted_currencies' => ['EUR']]);

    return [$hotel, adminOfHotel($hotel), fdBook($hotel, $type, [null], ['reservation_value' => 600, ...$attributes])];
}

function rpPay($test, $user, Reservation $reservation, array $payload = [])
{
    return fdPost($test, $user, "/api/reservation/{$reservation->id}/payments", $payload);
}

// Recording

it('records a deposit and then the rest, each as a Rooms sale', function () {
    [$hotel, $admin, $reservation] = rpSetup(['currency' => 'EUR'], 'Asia/Riyadh');
    $this->travelTo('2026-09-10 12:00:00');

    rpPay($this, $admin, $reservation, ['amount' => 200])
        ->assertCreated()
        ->assertJsonPath('body.item', "Reservation {$reservation->reservation_id}")
        ->assertJsonPath('body.category', 'rooms')
        ->assertJsonPath('body.source', 'reservation')
        ->assertJsonPath('body.amount', '200.00')
        ->assertJsonPath('body.currency', 'EUR')
        ->assertJsonPath('body.sold_at', '2026-09-10T12:00:00.000000Z')
        ->assertJsonPath('body.guest.id', $reservation->guest_id)
        ->assertJsonPath('body.reservation', ['id' => $reservation->id, 'code' => $reservation->reservation_id, 'rooms' => []])
        ->assertJsonPath('body.booking', null)
        ->assertJsonPath('body.room', null)
        ->assertJsonPath('body.created_by.id', $admin->id);

    rpPay($this, $admin, $reservation)->assertCreated()->assertJsonPath('body.amount', '400.00');

    expect(Sale::withoutGlobalScopes()->where('reservation_id', $reservation->id)->count())->toBe(2)
        ->and($reservation->fresh()->status)->toBe(ReservationStatus::CONFIRMED);
});

it('refuses more than what is left, and anything once nothing is left', function () {
    [, $admin, $reservation] = rpSetup();
    rpPay($this, $admin, $reservation, ['amount' => 200])->assertCreated();

    rpPay($this, $admin, $reservation, ['amount' => 500])
        ->assertStatus(422)
        ->assertJsonPath('errors.amount.0', 'Only 400.00 USD is left to pay.');
    rpPay($this, $admin, $reservation)->assertCreated();
    rpPay($this, $admin, $reservation, ['amount' => 1])->assertStatus(409);

    expect(Sale::withoutGlobalScopes()->count())->toBe(2);
});

it('needs an amount and sets no limit when the reservation has no value', function () {
    [, $admin, $reservation] = rpSetup(['reservation_value' => 0]);

    rpPay($this, $admin, $reservation)->assertJsonValidationErrors('amount');
    rpPay($this, $admin, $reservation, ['amount' => 5000])->assertCreated();
    rpPay($this, $admin, $reservation, ['amount' => 5000])->assertCreated();
});

it('accepts every status but cancelled, and changes none', function (ReservationStatus $status) {
    [, $admin, $reservation] = rpSetup();
    $reservation->forceFill(['status' => $status])->saveQuietly();

    $response = rpPay($this, $admin, $reservation, ['amount' => 100]);

    $status === ReservationStatus::CANCELLED ? $response->assertStatus(422) : $response->assertCreated();
    expect($reservation->fresh()->status)->toBe($status)
        ->and(Sale::withoutGlobalScopes()->count())->toBe($status === ReservationStatus::CANCELLED ? 0 : 1);
})->with(ReservationStatus::cases());

it('reads a time with no offset as hotel time, and refuses a future one', function () {
    [, $admin, $reservation] = rpSetup(timezone: 'Asia/Riyadh');
    $this->travelTo('2026-09-10 12:00:00');

    rpPay($this, $admin, $reservation, ['amount' => 1, 'sold_at' => '2026-09-10 14:00'])
        ->assertCreated()
        ->assertJsonPath('body.sold_at', '2026-09-10T11:00:00.000000Z');
    rpPay($this, $admin, $reservation, ['amount' => 1, 'sold_at' => '2026-09-10 16:00'])
        ->assertJsonValidationErrors('sold_at');
});

it('refuses an amount that is not above zero in whole cents', function (mixed $amount) {
    [, $admin, $reservation] = rpSetup();

    rpPay($this, $admin, $reservation, ['amount' => $amount])->assertJsonValidationErrors('amount');
})->with([0, -5, '10.005', 'ten']);

// Access

it('needs both sales.add and reservations.view', function (array $permissions, int $status) {
    [$hotel, , $reservation] = rpSetup();

    rpPay($this, fdEmployee($hotel, $permissions), $reservation)->assertStatus($status);
})->with([
    'both' => [[Permission::SALES_ADD, Permission::RESERVATIONS_VIEW], 201],
    'no sales.add' => [[Permission::SALES_VIEW, Permission::RESERVATIONS_VIEW], 403],
    'no reservations.view' => [[Permission::SALES_ADD], 403],
]);

it('does not find another hotel\'s reservation', function () {
    [, , $reservation] = rpSetup();

    rpPay($this, adminOfHotel(avHotel()), $reservation)->assertNotFound();

    expect(Sale::withoutGlobalScopes()->count())->toBe(0);
});

// Currency

it('keeps the currency while a payment exists, and lets it change once voided', function () {
    [, $admin, $reservation] = rpSetup();
    rpPay($this, $admin, $reservation, ['amount' => 200])->assertCreated();
    $change = fn (string $currency) => abPatch($this, $admin, "/api/reservation/{$reservation->id}", ['currency' => $currency]);

    $change('EUR')->assertJsonValidationErrors('currency');
    // The Admin AI's update goes through the same writer.
    expect(fn () => ReservationCreator::update($reservation->fresh(), ['currency' => 'EUR'], null))->toThrow(ValidationException::class);
    $change('USD')->assertOk();
    expect($reservation->fresh()->currency)->toBe('USD');

    $sale = Sale::withoutGlobalScopes()->sole();
    fdPost($this, $admin, "/api/sales/{$sale->id}/void", ['reason' => 'Wrong'])->assertOk();
    $change('EUR')->assertOk();

    expect($reservation->fresh()->currency)->toBe('EUR');
});

it('keeps the currency when a deleted reservation with a payment comes back', function () {
    [$hotel, $admin, $reservation] = rpSetup();
    rpPay($this, $admin, $reservation, ['amount' => 200])->assertCreated();
    $type = DB::table('reservation_rooms')->where('reservation_id', $reservation->id)->value('room_type_id');
    ReservationCreator::delete($reservation);

    expect(fn () => ReservationCreator::create([
        'hotel_id' => $hotel->id,
        'guest_id' => $reservation->guest_id,
        'reservation_id' => $reservation->reservation_id,
        'arrival_date' => now()->toDateString(),
        'departure_date' => now()->addDay()->toDateString(),
        'status' => 'confirmed',
        'currency' => 'EUR',
    ], [['room_type_id' => $type, 'room_id' => null]]))->toThrow(ValidationException::class);
});

// Showing

it('shows the balance on every answer about a reservation', function () {
    [$hotel, $type, $rooms] = fdHotel(3);
    $admin = adminOfHotel($hotel);
    $none = ['status' => 'not_paid', 'paid' => '0.00', 'left' => '600.00', 'can_be_paid' => true];
    $make = fn () => fdBook($hotel, $type, [null], ['reservation_value' => 600]);

    $reservation = $make();
    expect(fdGet($this, $admin, '/api/reservation')->json('body.data.0.payment'))->toBe($none)
        ->and(fdGet($this, $admin, "/api/reservation/{$reservation->id}")->json('body.payment'))->toBe($none);

    fdPost($this, $admin, '/api/reservation', [
        'hotel_id' => $hotel->id, 'reservation_id' => 'RES-NEW', 'guest_id' => $reservation->guest_id, 'arrival_date' => now()->addWeek()->toDateString(),
        'departure_date' => now()->addDays(9)->toDateString(), 'reservation_value' => 600, 'rooms' => [['room_type_id' => $type->id]],
    ])->assertCreated()->assertJsonPath('body.payment', $none);
    abPatch($this, $admin, "/api/reservation/{$reservation->id}", ['special_requests' => 'Late'])->assertOk()->assertJsonPath('body.payment', $none);

    $line = $reservation->reservationRooms()->sole();
    $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')
        ->putJson("/api/reservation/{$reservation->id}/rooms", ['assignments' => [['line_id' => $line->id, 'room_id' => $rooms[0]->id]]])
        ->assertOk()->assertJsonPath('body.reservation.payment', $none);
    fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-in")->assertOk()->assertJsonPath('body.reservation.payment', $none);
    fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-out")->assertOk()->assertJsonPath('body.reservation.payment', $none);

    fdPost($this, $admin, "/api/reservation/{$make()->id}/no-show", ['reason' => 'Never came'])->assertOk()->assertJsonPath('body.reservation.payment', $none);
});

it('follows payments, voids and value changes', function () {
    [, $admin, $reservation] = rpSetup();
    $shows = fn (string $status, string $paid, string $left, bool $canBePaid) => expect(fdGet($this, $admin, "/api/reservation/{$reservation->id}")->json('body.payment'))
        ->toBe(['status' => $status, 'paid' => $paid, 'left' => $left, 'can_be_paid' => $canBePaid]);

    rpPay($this, $admin, $reservation, ['amount' => 200])->assertCreated();
    $shows('partly_paid', '200.00', '400.00', true);
    $second = rpPay($this, $admin, $reservation)->assertCreated()->json('body.id');
    $shows('paid', '600.00', '0.00', false);
    fdPost($this, $admin, "/api/sales/{$second}/void", ['reason' => 'Entered twice'])->assertOk();
    $shows('partly_paid', '200.00', '400.00', true);
    $reservation->forceFill(['reservation_value' => 100])->saveQuietly();
    $shows('paid', '200.00', '0.00', false);
});

it('lists the payments on the detail, newest first, to those who may view sales', function () {
    [$hotel, $admin, $reservation] = rpSetup();
    $old = makeSale($hotel, ['reservation_id' => $reservation->id, 'amount' => 100, 'sold_at' => now()->subDay()]);
    $voided = makeSale($hotel, ['reservation_id' => $reservation->id, 'amount' => 50, 'voided' => true]);

    $body = fdGet($this, $admin, "/api/reservation/{$reservation->id}")->assertOk()->json('body');
    expect(array_column($body['payments'], 'id'))->toBe([$voided->id, $old->id])
        ->and($body['payments'][0])->toMatchArray(['voided' => true, 'void_reason' => 'Entered twice'])
        ->and(fdGet($this, $admin, '/api/reservation')->json('body.data.0'))->not->toHaveKey('payments');

    $viewer = fdEmployee($hotel, [Permission::RESERVATIONS_VIEW]);
    $seen = fdGet($this, $viewer, "/api/reservation/{$reservation->id}")->assertOk()->json('body');
    expect($seen)->not->toHaveKey('payments')
        ->and($seen['payment']['paid'])->toBe('100.00');
});

it('leaves the balance off a reservation nested in another record', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [$rooms[0]->id]);
    [$stay] = fdStays($reservation);

    $nested = fdGet($this, adminOfHotel($hotel), "/api/stays/{$stay->id}")->assertOk()->json('body.reservation');

    expect($nested)->not->toBeNull()->not->toHaveKey('payment')->not->toHaveKey('payments');
});

it('lists one reservation or twenty with the same number of queries', function () {
    [$hotel, $type] = fdHotel(20);
    $admin = adminOfHotel($hotel);
    $count = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        fdGet($this, $admin, '/api/reservation?per_page=50')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $book = function () use ($hotel, $type) {
        $reservation = fdBook($hotel, $type, [null]);
        makeSale($hotel, ['reservation_id' => $reservation->id, 'amount' => 10]);
    };

    $book();
    $count();   // warms what is read once per process
    $one = $count();
    for ($i = 0; $i < 19; $i++) {
        $book();
    }

    expect($count())->toBe($one);
});

it('keeps a deposit after the reservation is cancelled or deleted', function () {
    [, $admin, $reservation] = rpSetup();
    $sale = rpPay($this, $admin, $reservation, ['amount' => 200])->json('body.id');

    ReservationCreator::update($reservation->fresh(), ['status' => 'cancelled'], null);
    ReservationCreator::delete($reservation->fresh());

    fdGet($this, $admin, "/api/sales/{$sale}")->assertOk()
        ->assertJsonPath('body.voided', false)
        ->assertJsonPath('body.reservation.code', $reservation->reservation_id);
});

// The reservation's rooms on its sales

/** @return list<array{id: string, room_number: string}> */
function rpRooms(Room ...$rooms): array
{
    return array_map(fn (Room $room) => ['id' => $room->id, 'room_number' => $room->room_number], array_values($rooms));
}

it('shows the reservation\'s room on every answer about its sale, and stores none', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $admin = adminOfHotel($hotel);
    $reservation = fdBook($hotel, $type, [$rooms[0]->id]);
    $expected = rpRooms($rooms[0]);

    $sale = rpPay($this, $admin, $reservation, ['amount' => 50])->assertCreated()
        ->assertJsonPath('body.room', null)
        ->assertJsonPath('body.reservation.rooms', $expected)
        ->json('body.id');

    fdGet($this, $admin, '/api/sales')->assertOk()->assertJsonPath('body.data.0.reservation.rooms', $expected);
    fdGet($this, $admin, "/api/sales/{$sale}")->assertOk()->assertJsonPath('body.reservation.rooms', $expected);
    fdGet($this, $admin, "/api/reservation/{$reservation->id}")->assertOk()->assertJsonPath('body.payments.0.reservation.rooms', $expected);
    fdPost($this, $admin, "/api/sales/{$sale}/void", ['reason' => 'Wrong'])->assertOk()->assertJsonPath('body.reservation.rooms', $expected);

    expect(Sale::withoutGlobalScopes()->sole()->room_id)->toBeNull();
});

it('lists the live rooms in line order, without cancelled or unassigned lines', function () {
    [$hotel, $type, $rooms] = fdHotel(4);
    $admin = adminOfHotel($hotel);
    $reservation = fdBook($hotel, $type, [$rooms[2]->id, null, $rooms[0]->id, $rooms[1]->id]);
    $sale = makeSale($hotel, ['reservation_id' => $reservation->id]);
    $shown = fn () => fdGet($this, $admin, "/api/sales/{$sale->id}")->assertOk()->json('body.reservation.rooms');

    $lines = $reservation->reservationRooms()->with('room')->get()->filter(fn (ReservationRoom $line) => $line->room !== null);
    expect($shown())->toHaveCount(3)->toBe(rpRooms(...$lines->pluck('room')));

    $lines->first()->forceFill(['status' => ReservationRoomStatus::CANCELLED])->saveQuietly();
    expect($shown())->toBe(rpRooms(...$lines->skip(1)->pluck('room')));
});

it('still shows the rooms of a deleted reservation', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $reservation = fdBook($hotel, $type, [$rooms[0]->id]);
    $sale = makeSale($hotel, ['reservation_id' => $reservation->id]);
    ReservationCreator::delete($reservation);

    fdGet($this, adminOfHotel($hotel), "/api/sales/{$sale->id}")->assertOk()
        ->assertJsonPath('body.reservation', ['id' => $reservation->id, 'code' => $reservation->reservation_id, 'rooms' => rpRooms($rooms[0])]);
});

it('keeps the reservation null on a sale without one', function () {
    [$hotel] = fdHotel(1);
    $sale = makeSale($hotel);

    fdGet($this, adminOfHotel($hotel), "/api/sales/{$sale->id}")->assertOk()->assertJsonPath('body.reservation', null);
});

it('lists one sale or ten with the same number of queries', function () {
    [$hotel, $type, $rooms] = fdHotel(10);
    $admin = adminOfHotel($hotel);
    $sell = fn (Room $room) => makeSale($hotel, ['reservation_id' => fdBook($hotel, $type, [$room->id])->id]);
    $count = function (int $sales) use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        fdGet($this, $admin, '/api/sales?per_page=50')->assertOk()->assertJsonCount($sales, 'body.data');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $sell($rooms[0]);
    $count(1);   // warms what is read once per process
    $one = $count(1);
    foreach (array_slice([...$rooms], 1) as $room) {
        $sell($room);
    }

    expect($count(10))->toBe($one);
});

// Another currency (spec 052). rpSetup's hotel is in USD and also takes EUR.

it('records what was received in another currency and what it covers', function () {
    [, $admin, $reservation] = rpSetup();

    $sale = rpPay($this, $admin, $reservation, ['currency' => 'EUR', 'amount' => 270, 'covered_amount' => 300])
        ->assertCreated()
        ->assertJsonPath('body.currency', 'EUR')
        ->assertJsonPath('body.amount', '270.00')
        ->assertJsonPath('body.covered_amount', '300.00')
        ->assertJsonPath('body.covered_currency', 'USD')
        ->json('body.id');
    $balance = fn () => fdGet($this, $admin, "/api/reservation/{$reservation->id}")->json('body.payment');

    expect($balance())->toBe(['status' => 'partly_paid', 'paid' => '300.00', 'left' => '300.00', 'can_be_paid' => true])
        ->and(fdGet($this, $admin, '/api/sales/summary')->json('body.currencies.0'))->toMatchArray(['currency' => 'EUR', 'total' => '270.00']);

    fdPost($this, $admin, "/api/sales/{$sale}/void", ['reason' => 'Wrong'])->assertOk();

    expect($balance()['left'])->toBe('600.00')
        ->and(fdGet($this, $admin, '/api/sales/summary')->json('body.currencies'))->toBe([]);
});

it('stores the same pair twice for a payment in the reservation currency', function () {
    [, $admin, $reservation] = rpSetup();

    rpPay($this, $admin, $reservation, ['amount' => 200, 'currency' => 'usd'])
        ->assertCreated()
        ->assertJsonPath('body.covered_amount', '200.00')
        ->assertJsonPath('body.covered_currency', 'USD');
});

it('never guesses either amount of another currency', function (array $payload, string $field) {
    [, $admin, $reservation] = rpSetup();

    rpPay($this, $admin, $reservation, $payload)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(Sale::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'no covered amount' => [['currency' => 'EUR', 'amount' => 270], 'covered_amount'],
    'no received amount' => [['currency' => 'EUR', 'covered_amount' => 300], 'amount'],
    'covered amount in the same currency' => [['amount' => 100, 'covered_amount' => 100], 'covered_amount'],
    'a currency the hotel does not take' => [['currency' => 'GBP', 'amount' => 100, 'covered_amount' => 100], 'currency'],
    'covering more than is left' => [['currency' => 'EUR', 'amount' => 1, 'covered_amount' => 601], 'covered_amount'],
]);

it('limits what is covered, not what was received', function () {
    [, $admin, $reservation] = rpSetup();

    rpPay($this, $admin, $reservation, ['currency' => 'EUR', 'amount' => 5000, 'covered_amount' => 300])->assertCreated();
    rpPay($this, $admin, $reservation, ['currency' => 'EUR', 'amount' => 1, 'covered_amount' => 400])
        ->assertJsonPath('errors.covered_amount.0', 'Only 300.00 USD is left to pay.');
});

it('sets no limit on another currency when the reservation has no value', function () {
    [, $admin, $reservation] = rpSetup(['reservation_value' => 0]);

    rpPay($this, $admin, $reservation, ['currency' => 'EUR', 'amount' => 900, 'covered_amount' => 1000])->assertCreated();
});
