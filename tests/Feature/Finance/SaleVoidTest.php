<?php

use App\Models\EventLog;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'features.sales' => true]);
});

it('voids a sale with a reason: still listed, counted nowhere, and its booking can be paid again', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $booking = slBooking($hotel);
    $sale = makeSale($hotel, ['booking_id' => $booking->id]);

    fdPost($this, $admin, "/api/sales/{$sale->id}/void", ['reason' => 'Wrong amount'])
        ->assertOk()
        ->assertJsonPath('body.voided', true)
        ->assertJsonPath('body.void_reason', 'Wrong amount')
        ->assertJsonPath('body.voided_by.id', $admin->id);

    expect(fdGet($this, $admin, '/api/sales')->json('body.data.0.id'))->toBe($sale->id)
        ->and(fdGet($this, $admin, '/api/sales/summary')->json('body.currencies'))->toBe([]);

    fdGet($this, $admin, "/api/booking/{$booking->id}")->assertJsonPath('body.paid', false)->assertJsonPath('body.can_be_paid', true);
    fdPost($this, $admin, "/api/booking/{$booking->id}/pay", ['amount' => 55])->assertCreated();
});

it('needs a reason', function (mixed $reason) {
    $hotel = avHotel();
    $sale = makeSale($hotel);

    fdPost($this, adminOfHotel($hotel), "/api/sales/{$sale->id}/void", ['reason' => $reason])->assertUnprocessable()->assertJsonValidationErrors('reason');

    expect($sale->fresh()->voided_at)->toBeNull();
})->with(['', '   ', fn () => str_repeat('a', 501)]);

it('refuses a second void and keeps the first reason', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $sale = makeSale($hotel);

    fdPost($this, $admin, "/api/sales/{$sale->id}/void", ['reason' => 'First'])->assertOk();
    fdPost($this, $admin, "/api/sales/{$sale->id}/void", ['reason' => 'Second'])->assertConflict();

    expect($sale->fresh()->void_reason)->toBe('First');
});

it('offers no way to edit or delete a sale', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $sale = makeSale($hotel);

    foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
        $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')->json($method, "/api/sales/{$sale->id}", ['amount' => 1])->assertStatus(405);
    }

    foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
        expect($admin->can($ability, $sale))->toBeFalse();
    }
});

it('keeps who added and voided a sale in its history', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $id = fdPost($this, $admin, '/api/sales', ['item' => 'Tea', 'category' => 'food_drinks', 'amount' => 3])->assertCreated()->json('body.id');
    fdPost($this, $admin, "/api/sales/{$id}/void", ['reason' => 'Entered twice'])->assertOk();

    $events = EventLog::withoutGlobalScopes()->where('subject_id', $id)->orderBy('id')->get();

    expect($events->pluck('event_type')->all())->toBe(['sale.created', 'sale.voided'])
        ->and($events->pluck('actor_id')->unique()->all())->toBe([$admin->id])
        ->and($events->last()->reason)->toBe('Entered twice');

    expect(json_encode(fdGet($this, $admin, "/api/history/sale/{$id}")->assertOk()->json('body')))->toContain('sale.voided');
});
