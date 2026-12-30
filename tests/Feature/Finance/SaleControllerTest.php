<?php

use App\Enums\Permission;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

// Adding

it('adds a sale with no guest, at the hotel time now and in the hotel currency', function () {
    $hotel = avHotel('Africa/Cairo');
    $admin = adminOfHotel($hotel);
    $this->travelTo('2026-09-10 12:00:00');

    fdPost($this, $admin, '/api/sales', ['item' => 'Massage', 'category' => 'activities', 'amount' => 40, 'hotel_id' => avHotel()->id])
        ->assertCreated()
        ->assertJsonPath('body.item', 'Massage')
        ->assertJsonPath('body.amount', '40.00')
        ->assertJsonPath('body.currency', $hotel->currency)
        ->assertJsonPath('body.sold_at', '2026-09-10T12:00:00.000000Z')
        ->assertJsonPath('body.guest', null)
        ->assertJsonPath('body.source', 'manual')
        ->assertJsonPath('body.created_by.id', $admin->id)
        ->assertJsonPath('body.voided', false);

    expect(Sale::withoutGlobalScopes()->sole()->hotel_id)->toBe($hotel->id);
});

it('reads a time with no offset as the hotel local time', function () {
    $hotel = avHotel('Asia/Riyadh');

    fdPost($this, adminOfHotel($hotel), '/api/sales', ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => '3.5', 'sold_at' => '2026-09-10 15:00'])
        ->assertCreated()
        ->assertJsonPath('body.sold_at', '2026-09-10T12:00:00.000000Z');
});

it('gives the sale to the guest staying then, in the room they had then', function () {
    [$hotel, $type, $rooms] = fdHotel(2);
    $stay = slStay($hotel, $type, $rooms[0], '2026-09-08 14:00');
    slMove($stay, $rooms[0], $rooms[1], '2026-09-10 10:00');
    $add = fn (string $at) => fdPost($this, adminOfHotel($hotel), '/api/sales', [
        'item' => 'Massage', 'category' => 'activities', 'amount' => 40, 'stay_id' => $stay->id, 'sold_at' => $at,
    ])->assertCreated();

    $add('2026-09-09 10:00')->assertJsonPath('body.guest.name', 'Sara Ali')->assertJsonPath('body.room.room_number', $rooms[0]->room_number);
    $add('2026-09-11 10:00')->assertJsonPath('body.room.room_number', $rooms[1]->room_number);
});

it('refuses a guest who was not staying at the time of sale, or is another hotel\'s', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    [$other, $otherType, $otherRooms] = fdHotel(1);
    $stay = slStay($hotel, $type, $rooms[0], '2026-09-08 14:00', '2026-09-10 11:00');
    $foreign = slStay($other, $otherType, $otherRooms[0], '2026-09-08 14:00');

    foreach ([[$stay->id, '2026-09-10 12:00'], [$stay->id, '2026-09-08 13:00'], [$foreign->id, '2026-09-09 12:00']] as [$id, $at]) {
        fdPost($this, adminOfHotel($hotel), '/api/sales', ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 3, 'stay_id' => $id, 'sold_at' => $at])
            ->assertUnprocessable()->assertJsonValidationErrors('stay_id');
    }

    expect(Sale::withoutGlobalScopes()->count())->toBe(0);
});

it('names the field that is wrong and saves nothing', function (string $field, mixed $value) {
    $hotel = avHotel();

    fdPost($this, adminOfHotel($hotel), '/api/sales', ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 3, $field => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(Sale::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'no item' => ['item', ''],
    'zero' => ['amount', 0],
    'negative' => ['amount', -5],
    'three decimals' => ['amount', '1.234'],
    'not a number' => ['amount', '1,200'],
    'too large' => ['amount', '10000000000'],
    'unknown category' => ['category', 'casino'],
    'currency' => ['currency', 'US1'],
    'future' => ['sold_at', '2099-01-01 10:00'],
]);

// Viewing

it('lists this month by default, newest first, and any dates asked for', function () {
    $hotel = avHotel();
    $this->travelTo('2026-09-15 12:00:00');
    $old = makeSale($hotel, ['sold_at' => '2026-08-31 23:59:59']);
    $first = makeSale($hotel, ['sold_at' => '2026-09-01 00:00:00']);
    $second = makeSale($hotel, ['sold_at' => '2026-09-14 10:00:00']);
    $ids = fn (string $query = '') => array_column(fdGet($this, adminOfHotel($hotel), "/api/sales{$query}")->assertOk()->json('body.data'), 'id');

    expect($ids())->toBe([$second->id, $first->id])
        ->and($ids('?sort=sold_at'))->toBe([$first->id, $second->id])
        ->and($ids('?from=2026-08-01&to=2026-08-31'))->toBe([$old->id])
        ->and($ids('?to=2026-08-31'))->toBe([$old->id])
        ->and($ids('?from=2026-08-31'))->toHaveCount(3);
});

it('filters and searches the list', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $stay = slStay($hotel, $type, $rooms[0], now()->subDay()->toDateTimeString());
    $spa = makeSale($hotel, ['item' => 'Massage', 'category' => 'activities', 'guest_id' => $stay->guest_id, 'stay_id' => $stay->id]);
    $bar = makeSale($hotel, ['item' => 'Tea 100%', 'category' => 'food_drinks', 'receipt_number' => 'POS-77', 'source' => 'import']);
    $void = makeSale($hotel, ['item' => 'Mistake', 'category' => 'other', 'voided' => true]);
    $ids = fn (string $query) => collect(fdGet($this, adminOfHotel($hotel), "/api/sales?{$query}")->assertOk()->json('body.data'))->pluck('id')->sort()->values()->all();
    $sorted = fn (Sale ...$sales) => collect($sales)->pluck('id')->sort()->values()->all();

    expect($ids(''))->toBe($sorted($spa, $bar, $void))
        ->and($ids('category=activities'))->toBe([$spa->id])
        ->and($ids("guest_id={$stay->guest_id}"))->toBe([$spa->id])
        ->and($ids('no_guest=1'))->toBe($sorted($bar, $void))
        ->and($ids('voided=1'))->toBe([$void->id])
        ->and($ids('voided=0'))->toBe($sorted($spa, $bar))
        ->and($ids('search=massage'))->toBe([$spa->id])
        ->and($ids('search=pos-77'))->toBe([$bar->id])
        ->and($ids('search=sara+ali'))->toBe([$spa->id])
        ->and($ids('search=%25'))->toBe([$bar->id]);
});

it('refuses filters that make no sense', function (string $query, string $field) {
    fdGet($this, adminOfHotel(avHotel()), "/api/sales?{$query}")->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['no_guest=1&guest_id=5f0a9b1e-3f51-4c0e-9d0f-111111111111', 'guest_id'],
    ['from=2026-09-10&to=2026-09-01', 'to'],
    ['sort=hotel_id', 'sort'],
    ['category=casino', 'category'],
    ['filter[item]=Tea', 'filter'],
]);

it('shows short records only, never the whole guest, booking or user', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $stay = slStay($hotel, $type, $rooms[0], now()->subDay()->toDateTimeString());
    $booking = slBooking($hotel, ['guest_id' => $stay->guest_id]);
    $sale = makeSale($hotel, ['guest_id' => $stay->guest_id, 'room_id' => $rooms[0]->id, 'booking_id' => $booking->id, 'created_by_user_id' => adminOfHotel($hotel)->id]);

    $body = fdGet($this, adminOfHotel($hotel), "/api/sales/{$sale->id}")->assertOk()->json('body');

    expect($body['guest'])->toBe(['id' => $stay->guest_id, 'name' => 'Sara Ali'])
        ->and($body['room'])->toBe(['id' => $rooms[0]->id, 'room_number' => $rooms[0]->room_number])
        ->and($body['booking'])->toBe(['id' => $booking->id, 'reference' => $booking->reference])
        ->and(array_keys($body['created_by']))->toBe(['id', 'name']);
});

it('offers the guests in the house at the time of sale, by name or room', function () {
    [$hotel, $type, $rooms] = fdHotel(2);
    $rooms[0]->update(['room_number' => '9']);
    $rooms[1]->update(['room_number' => '10']);
    $sara = slStay($hotel, $type, $rooms[0], '2026-09-08 14:00', '2026-09-10 11:00');
    $omar = slStay($hotel, $type, $rooms[1], '2026-09-09 14:00', null, ['first_name' => 'Omar', 'last_name' => 'Nabil']);
    $options = fn (string $query) => array_column(fdGet($this, adminOfHotel($hotel), "/api/sales/stay-options?{$query}")->assertOk()->json('body'), 'stay_id');

    expect($options(''))->toBe([$omar->id])
        ->and($options('sold_at=2026-09-09+20:00'))->toBe([$sara->id, $omar->id])
        ->and($options('sold_at=2026-09-09+20:00&search=sara'))->toBe([$sara->id])
        ->and($options('sold_at=2026-09-09+20:00&search='.$rooms[1]->room_number))->toBe([$omar->id]);
});

it('offers at most 20 guests', function () {
    [$hotel, $type, $rooms] = fdHotel(21);
    foreach ($rooms as $room) {
        slStay($hotel, $type, $room, now()->subDay()->toDateTimeString());
    }

    expect(fdGet($this, adminOfHotel($hotel), '/api/sales/stay-options')->assertOk()->json('body'))->toHaveCount(20);
});

it('keeps one hotel out of another hotel sales (spec 049)', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    [$other, $otherType, $otherRooms] = fdHotel(1);
    slStay($other, $otherType, $otherRooms[0], now()->subDay()->toDateTimeString());
    $sale = makeSale($other);
    $booking = slBooking($other);
    $admin = adminOfHotel($hotel);

    expect(fdGet($this, $admin, '/api/sales')->assertOk()->json('body.data'))->toBe([])
        ->and(fdGet($this, $admin, '/api/sales/summary')->assertOk()->json('body.currencies'))->toBe([])
        ->and(fdGet($this, $admin, '/api/sales/stay-options')->assertOk()->json('body'))->toBe([]);

    fdGet($this, $admin, "/api/sales/{$sale->id}")->assertNotFound();
    fdPost($this, $admin, "/api/sales/{$sale->id}/void", ['reason' => 'x'])->assertNotFound();
    fdPost($this, $admin, "/api/booking/{$booking->id}/pay")->assertNotFound();

    expect($sale->fresh()->voided_at)->toBeNull();
});

it('asks for the permission each action needs', function () {
    Storage::fake('local');
    $hotel = avHotel();
    $sale = makeSale($hotel);
    $booking = slBooking($hotel);
    $calls = [
        [Permission::SALES_VIEW, fn ($user) => fdGet($this, $user, '/api/sales')],
        [Permission::SALES_VIEW, fn ($user) => fdGet($this, $user, '/api/sales/summary')],
        [Permission::SALES_VIEW, fn ($user) => fdGet($this, $user, "/api/sales/{$sale->id}")],
        [Permission::SALES_ADD, fn ($user) => fdGet($this, $user, '/api/sales/stay-options')],
        [Permission::SALES_ADD, fn ($user) => fdGet($this, $user, '/api/sales/import/template')],
        [Permission::SALES_ADD, fn ($user) => fdPost($this, $user, '/api/sales', ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 3])],
        [Permission::SALES_ADD, fn ($user) => iuUpload($user, 'sales', slCsv([slRow('R-1')]))],
        [Permission::SALES_ADD, fn ($user) => fdPost($this, $user, "/api/booking/{$booking->id}/pay")],
        [Permission::SALES_VOID, fn ($user) => fdPost($this, $user, "/api/sales/{$sale->id}/void", ['reason' => 'Mistake'])],
    ];
    $sales = [Permission::SALES_VIEW, Permission::SALES_ADD, Permission::SALES_VOID];

    foreach ($calls as [$needed, $call]) {
        $others = array_values(array_filter($sales, fn (Permission $permission) => $permission !== $needed));

        $call(fdEmployee($hotel, [...$others, Permission::BOOKINGS_VIEW]))->assertForbidden();
        expect($call(fdEmployee($hotel, [$needed, Permission::BOOKINGS_VIEW]))->getStatusCode())->toBeLessThan(300);
    }

    foreach ($sales as $permission) {
        expect(Permission::employeeDefaults())->not->toContain($permission);
    }
});

it('records room payments only on the reservation', function () {
    $hotel = avHotel();

    fdPost($this, adminOfHotel($hotel), '/api/sales', ['item' => 'Room', 'category' => 'rooms', 'amount' => 100])
        ->assertUnprocessable()
        ->assertJsonPath('errors.category.0', 'Record room payments on the reservation, with Mark as paid.');

    expect(Sale::withoutGlobalScopes()->count())->toBe(0);
});

it('writes no sale anywhere in a stay', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $admin = adminOfHotel($hotel);
    [$stay] = fdStays(fdBook($hotel, $type, [$rooms[0]->id]));

    fdPost($this, $admin, "/api/stays/{$stay->id}/check-in")->assertOk();
    $booking = abBook($hotel, abActivity($hotel), now($hotel->timezone)->toDateString(), attributes: ['stay_id' => $stay->id]);
    fdPost($this, $admin, "/api/booking/{$booking->id}/status", ['status' => 'confirmed'])->assertOk();
    fdPost($this, $admin, "/api/booking/{$booking->id}/status", ['status' => 'realised'])->assertOk();
    fdPost($this, $admin, "/api/stays/{$stay->id}/check-out")->assertOk();

    expect(Sale::withoutGlobalScopes()->count())->toBe(0);
});
