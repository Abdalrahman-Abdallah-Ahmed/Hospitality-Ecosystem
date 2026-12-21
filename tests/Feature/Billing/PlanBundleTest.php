<?php

use App\Enums\OrderKind;
use App\Models\Order;
use App\Services\Billing\PlanLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 045, User Story 1: a plan is a bundle (one price for the account, a hotel
| limit, a room limit per hotel, credits, features), and a choice is checked
| hotel by hotel (Q1 to Q4, Q16, Q20).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('lists a plan as a bundle, without bands (Q1)', function () {
    [$owner] = blAccount();
    blPlan('growth', 450_000, credits: 5000, maxHotels: 3, maxRooms: 100);

    $plan = blCall($owner, 'GET', '/api/plans')->assertOk()->json('body.data.0');

    expect($plan)->toMatchArray([
        'code' => 'growth', 'currency' => 'EGP', 'price_minor' => 450_000, 'included_credits' => 5000,
        'max_hotels' => 3, 'max_rooms_per_hotel' => 100,
    ])->and($plan)->toHaveKey('ai_features')->not->toHaveKeys(['bands', 'max_rooms']);
});

it('charges the plan price once, for an account of several hotels (Q2)', function () {
    [$owner, $account] = blAccount([20, 20]);
    $version = blPlan('bundle', 400_000, maxHotels: 3, maxRooms: 30);

    $body = blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $version->plan_id])->assertCreated()->json('body');
    $order = Order::with('lines')->findOrFail($body['pending_choice']['order_id']);

    expect($order->kind)->toBe(OrderKind::FIRST_PERIOD)
        ->and($order->lines)->toHaveCount(1)
        ->and($order->lines[0]->only(['plan_name', 'plan_version', 'fee_minor', 'net_minor']))
        ->toBe(['plan_name' => 'Bundle', 'plan_version' => 1, 'fee_minor' => 400_000, 'net_minor' => 400_000])
        ->and($order->net_minor)->toBe(400_000);
});

it('refuses a plan whose room limit one hotel is over, and names that hotel (Q3)', function () {
    [$owner, $account, [, $big]] = blAccount([10, 45]);
    $version = blPlan('small', maxRooms: 30);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $version->plan_id])
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'plan_limit')
        ->assertJsonPath('body.limit', 'rooms')
        ->assertJsonPath('body.max', 30)
        ->assertJsonPath('body.current', 45)
        ->assertJsonPath('body.hotel.id', $big->id)
        ->assertJsonPath('body.hotel.name', $big->name);

    expect($account->subscription->fresh()->pending_order_id)->toBeNull();
});

it('refuses a plan with fewer hotels than the account holds (Q4)', function () {
    [$owner] = blAccount([3, 3, 3, 3]);
    $version = blPlan('three', maxHotels: 3);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $version->plan_id])
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'plan_limit')
        ->assertJsonPath('body.limit', 'hotels')
        ->assertJsonPath('body.max', 3)
        ->assertJsonPath('body.current', 4)
        ->assertJsonPath('body.hotel', null);
});

it('names the fullest hotel when several are over, and the hotel count first', function () {
    [, $account, [, $fuller]] = blAccount([35, 50, 40]);
    $limits = app(PlanLimits::class);

    $breach = $limits->breachOf($account, blPlan('thirty', maxRooms: 30));
    expect($breach)->toMatchArray(['limit' => 'rooms', 'max' => 30, 'current' => 50])
        ->and($breach['hotel']['id'])->toBe($fuller->id);

    // Over both limits: hotels are reported first.
    expect($limits->breachOf($account, blPlan('both', maxHotels: 2, maxRooms: 30)))
        ->toMatchArray(['limit' => 'hotels', 'max' => 2, 'current' => 3, 'hotel' => null]);

    expect($limits->breachOf($account, blPlan('roomy', maxHotels: 3, maxRooms: 50)))->toBeNull()
        ->and($limits->fits($account, blPlan('unlimited')))->toBeTrue();
});

it('never counts or names another account\'s hotels (Q16)', function () {
    [, $mine] = blAccount([10]);
    [, , [$theirs]] = blAccount([90, 90]);
    $limits = app(PlanLimits::class);

    expect($limits->breachOf($mine, blPlan('thirty', maxHotels: 1, maxRooms: 30)))->toBeNull();

    [$owner] = blAccount([40]);
    $breach = $limits->breachOf($owner->hotelGroup, blPlan('twenty', maxRooms: 20));
    expect($breach['current'])->toBe(40)->and($breach['hotel']['id'])->not->toBe($theirs->id);
});

it('refuses a super admin assigning a plan the account does not fit (Q20)', function () {
    [, $account] = blAccount([10, 45]);
    $version = blPlan('small', maxRooms: 30);

    blSuperAdmin()->postJson("/api/superadmin/accounts/{$account->id}/subscription/plan", ['plan_version_id' => $version->id])
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'plan_limit')
        ->assertJsonPath('body.limit', 'rooms')
        ->assertJsonPath('body.hotel.name', 'Billing Hotel 2');

    $active = blActivate($account2 = blAccount([5])[1], blPlan('wide', maxRooms: 100));
    blSuperAdmin()->postJson("/api/superadmin/accounts/{$account2->id}/subscription/plan", ['plan_version_id' => blPlan('one', 1, maxHotels: 1, maxRooms: 4)->id])
        ->assertStatus(422)->assertJsonPath('body.limit', 'rooms');
    expect($active->state->value)->toBe('active');
});
