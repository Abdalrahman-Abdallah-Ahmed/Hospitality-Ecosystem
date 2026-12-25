<?php

use App\Enums\ChargeModel;
use App\Enums\Permission;
use App\Models\Sale;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// The switch is deliberately not set here: the off cases exercise the default.
beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('is off when nothing is configured', function () {
    expect(config('features.sales'))->toBeFalse();
});

it('refuses every sales endpoint to every role while sales are off', function (string $actor) {
    $hotel = avHotel();
    $sale = makeSale($hotel);
    $booking = slBooking($hotel);
    $user = $actor === 'admin' ? adminOfHotel($hotel) : fdEmployee($hotel, [
        Permission::SALES_VIEW, Permission::SALES_ADD, Permission::SALES_VOID, Permission::BOOKINGS_VIEW,
    ]);

    foreach (['/api/sales', '/api/sales/summary', '/api/sales/stay-options', '/api/sales/import/template', "/api/sales/{$sale->id}", '/api/sales/'.fake()->uuid()] as $uri) {
        fdGet($this, $user, $uri)->assertNotFound()->assertJsonPath('message', 'The sales feature is not enabled.');
    }

    foreach ([
        '/api/sales' => ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 3],
        '/api/sales/import' => ['file' => slCsv([slRow('R-1')])],
        "/api/sales/{$sale->id}/void" => ['reason' => 'x'],
        "/api/booking/{$booking->id}/pay" => [],
    ] as $uri => $payload) {
        fdPost($this, $user, $uri, $payload)->assertNotFound()->assertJsonPath('message', 'The sales feature is not enabled.');
    }

    expect(Sale::withoutGlobalScopes()->count())->toBe(1)->and($sale->fresh()->voided_at)->toBeNull();
})->with(['admin', 'employee with every sales permission']);

it('still asks for authentication first', function () {
    $this->withHeaders(['X-API-KEY' => 'test-api-key'])->getJson('/api/sales')->assertUnauthorized();
});

it('shows no payment anywhere while off, and all of it once on', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $booking = slBooking($hotel);
    makeSale($hotel, ['booking_id' => $booking->id]);
    $payment = ['paid', 'can_be_paid', 'sale_id'];
    $settlement = ['settlement_rate', 'settled_value', 'settled_value_by_currency'];
    $groups = fn () => collect(fdGet($this, $admin, '/api/permissions')->assertOk()->json('body.groups'))->pluck('group');

    foreach ($payment as $key) {
        expect(fdGet($this, $admin, "/api/booking/{$booking->id}")->json('body'))->not->toHaveKey($key)
            ->and(fdGet($this, $admin, '/api/booking')->json('body.data.0'))->not->toHaveKey($key);
    }
    expect(array_intersect($settlement, array_keys(fdGet($this, $admin, '/api/analytics/conversion')->json('body'))))->toBe([])
        ->and($groups())->not->toContain('sales');

    config(['features.sales' => true]);

    expect(fdGet($this, $admin, "/api/booking/{$booking->id}")->json('body'))->toHaveKeys($payment)
        ->and(fdGet($this, $admin, '/api/analytics/conversion')->json('body'))->toHaveKeys($settlement)
        ->and($groups())->toContain('sales');
});

it('tells the frontend whether sales are on, and cannot be switched through the hotel', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);

    $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')->patchJson("/api/hotel/{$hotel->id}", ['sales_enabled' => true]);
    fdGet($this, $admin, "/api/hotel/{$hotel->id}")->assertOk()->assertJsonPath('body.sales_enabled', false);

    config(['features.sales' => true]);
    fdGet($this, $admin, "/api/hotel/{$hotel->id}")->assertJsonPath('body.sales_enabled', true);
});

it('writes no sale anywhere in a stay, even with sales on', function () {
    config(['features.sales' => true]);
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

it('mentions settlement in the notes only while sales are on', function () {
    [$admin, $hotel] = wp5AdminWithHotel();
    [$recommendation, $guest, $activity] = wp5Recommendation($hotel);
    wp5Booking($hotel, [
        'guest_id' => $guest->id, 'activity_id' => $activity->id, 'recommendation_id' => $recommendation->id,
        'charge_model' => ChargeModel::INCLUDED->value,
    ]);

    expect(fdGet($this, $admin, '/api/analytics/conversion')->json('body.notes'))->not->toContain('settlement rate');
    config(['features.sales' => true]);
    expect(fdGet($this, $admin, '/api/analytics/conversion')->json('body.notes'))->toContain('excluded from the settlement rate');
});

it('refuses to read a feature that is not configured', function () {
    Features::enabled('transactions');
})->throws(InvalidArgumentException::class, 'Unknown feature [transactions]');

it('leaves reservations as they were while sales are off', function () {
    [$hotel, $type, $rooms] = fdHotel(1);
    $admin = adminOfHotel($hotel);
    $reservation = fdBook($hotel, $type, [$rooms[0]->id]);
    makeSale($hotel, ['reservation_id' => $reservation->id]);

    fdPost($this, $admin, "/api/reservation/{$reservation->id}/payments")->assertNotFound()->assertJsonPath('message', 'The sales feature is not enabled.');

    $answers = [
        fdGet($this, $admin, "/api/reservation/{$reservation->id}")->assertOk()->json('body'),
        fdGet($this, $admin, '/api/reservation')->assertOk()->json('body.data.0'),
        abPatch($this, $admin, "/api/reservation/{$reservation->id}", ['special_requests' => 'Late'])->assertOk()->json('body'),
        fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-in")->assertOk()->json('body.reservation'),
        fdPost($this, $admin, "/api/reservation/{$reservation->id}/check-out")->assertOk()->json('body.reservation'),
    ];

    foreach ($answers as $answer) {
        expect($answer)->toHaveKey('id')->not->toHaveKey('payment')->not->toHaveKey('payments');
    }
});
