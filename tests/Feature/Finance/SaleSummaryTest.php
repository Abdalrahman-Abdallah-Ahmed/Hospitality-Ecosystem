<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'features.sales' => true]);
});

it('adds up sales by currency and category, leaving voided ones out', function () {
    $hotel = avHotel();
    $this->travelTo('2026-09-15 12:00:00');
    foreach ([['activities', '40.10', 'USD'], ['activities', '19.95', 'USD'], ['food_drinks', '0.05', 'USD'], ['other', '7', 'EUR']] as [$category, $amount, $currency]) {
        makeSale($hotel, ['category' => $category, 'amount' => $amount, 'currency' => $currency]);
    }
    makeSale($hotel, ['category' => 'activities', 'amount' => 500, 'voided' => true]);
    makeSale(avHotel(), ['category' => 'activities', 'amount' => 900]);

    expect(fdGet($this, adminOfHotel($hotel), '/api/sales/summary')->assertOk()->json('body'))->toBe([
        'from' => '2026-09-01',
        'to' => '2026-09-30',
        'currencies' => [
            ['currency' => 'EUR', 'total' => '7.00', 'count' => 1, 'categories' => [['category' => 'other', 'total' => '7.00', 'count' => 1]]],
            ['currency' => 'USD', 'total' => '60.10', 'count' => 3, 'categories' => [
                ['category' => 'activities', 'total' => '60.05', 'count' => 2],
                ['category' => 'food_drinks', 'total' => '0.05', 'count' => 1],
            ]],
        ],
    ]);
});

it('always equals the listed sales that are not voided, whatever the filter', function (string $filter) {
    [$hotel, $type, $rooms] = fdHotel(1);
    $stay = slStay($hotel, $type, $rooms[0], now()->subDay()->toDateTimeString());
    makeSale($hotel, ['item' => 'Massage', 'category' => 'activities', 'amount' => 40, 'guest_id' => $stay->guest_id]);
    makeSale($hotel, ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 3]);
    makeSale($hotel, ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 5, 'voided' => true]);
    makeSale($hotel, ['item' => 'Old', 'category' => 'food_drinks', 'amount' => 9, 'sold_at' => now()->subMonths(3)]);
    $query = str_replace('GUEST', $stay->guest_id, $filter);
    $admin = adminOfHotel($hotel);

    $listed = collect(fdGet($this, $admin, "/api/sales?voided=0&{$query}")->assertOk()->json('body.data'));
    $total = fdGet($this, $admin, "/api/sales/summary?{$query}")->assertOk()->json('body.currencies.0');

    expect($listed)->not->toBeEmpty()
        ->and((float) $total['total'])->toBe((float) $listed->sum('amount'))
        ->and($total['count'])->toBe($listed->count());
})->with(['', 'category=food_drinks', 'guest_id=GUEST', 'no_guest=1', 'search=tea', 'search=sara', fn () => 'from='.now()->subYear()->toDateString()]);

it('counts by the hotel day, not the UTC day', function () {
    $hotel = avHotel('Asia/Riyadh');   // three hours ahead
    makeSale($hotel, ['amount' => 1, 'sold_at' => '2026-02-28 20:59:59']);   // 23:59:59 on 28 February
    makeSale($hotel, ['amount' => 2, 'sold_at' => '2026-02-28 21:30:00']);   // 00:30 on 1 March
    makeSale($hotel, ['amount' => 4, 'sold_at' => '2026-03-31 20:59:59']);   // 23:59:59 on 31 March
    makeSale($hotel, ['amount' => 8, 'sold_at' => '2026-03-31 21:00:00']);   // 00:00 on 1 April
    $total = fn (string $from, string $to) => fdGet($this, adminOfHotel($hotel), "/api/sales/summary?from={$from}&to={$to}")->json('body.currencies.0.total');

    expect($total('2026-03-01', '2026-03-31'))->toBe('6.00')
        ->and($total('2026-02-01', '2026-02-28'))->toBe('1.00');
});

it('is empty when nothing was sold', function () {
    fdGet($this, adminOfHotel(avHotel()), '/api/sales/summary')->assertOk()->assertJsonPath('body.currencies', []);
});

it('counts room payments under Rooms, in the month each was received', function () {
    [$hotel, $type] = fdHotel(1, 'Asia/Riyadh');
    $this->travelTo('2026-05-20 12:00:00');
    $reservation = fdBook($hotel, $type, [null], ['reservation_value' => 600]);
    makeSale($hotel, ['reservation_id' => $reservation->id, 'item' => "Reservation {$reservation->reservation_id}", 'amount' => 200, 'sold_at' => '2026-03-05 10:00:00']);
    $may = makeSale($hotel, ['reservation_id' => $reservation->id, 'item' => "Reservation {$reservation->reservation_id}", 'amount' => 400]);
    makeSale($hotel, ['reservation_id' => $reservation->id, 'amount' => 99, 'voided' => true]);
    makeSale($hotel, ['category' => 'other', 'amount' => 1]);
    $admin = adminOfHotel($hotel);
    $summary = fn (string $query) => fdGet($this, $admin, "/api/sales/summary?{$query}")->assertOk()->json('body.currencies.0');

    expect($summary('from=2026-03-01&to=2026-03-31')['categories'])->toBe([['category' => 'rooms', 'total' => '200.00', 'count' => 1]])
        ->and($summary('')['categories'][0])->toBe(['category' => 'rooms', 'total' => '400.00', 'count' => 1])
        ->and($summary('category=rooms&from=2026-01-01')['total'])->toBe('600.00');

    $found = fdGet($this, $admin, "/api/sales?search={$reservation->reservation_id}&voided=0&from=2026-05-01")->assertOk()->json('body.data');
    expect(array_column($found, 'id'))->toBe([$may->id]);
});
