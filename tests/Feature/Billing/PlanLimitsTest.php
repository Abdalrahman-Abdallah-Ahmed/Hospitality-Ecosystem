<?php

use App\Ai\Tools\CreateRoomTool;
use App\Enums\SubscriptionState;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\Hotel;
use App\Models\Plan;
use App\Models\Room;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request;

/*
| Spec 044, User Story 4: a trial and the Free plan hold at most Free's hotels
| and rooms (FR-014, FR-015); a paid account over them cannot move to Free
| (FR-015a); rooms already there stay usable (FR-015b).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function plRoom(User $user, Hotel $hotel, string $number)
{
    return blCall($user, 'POST', '/api/room', ['hotel_id' => $hotel->id, 'room_number' => $number, 'room_type_id' => roomTypeIdFor($hotel)]);
}

it('gives a trial the Free plan\'s limits and holds rooms to them (FR-015)', function () {
    blFreePlan(maxHotels: 1, maxRooms: 3);
    [$owner, $account, [$hotel]] = blAccount([2]);

    expect($account->subscription->trial_room_limit)->toBe(3)
        ->and($account->subscription->trial_hotel_limit)->toBe(1);

    plRoom($owner, $hotel, '301')->assertCreated();
    plRoom($owner, $hotel, '302')
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'plan_limit')
        ->assertJsonPath('body.limit', 'rooms')
        ->assertJsonPath('body.max', 3)
        ->assertJsonPath('body.current', 3);
});

it('holds a Free account to its limits and lifts them on upgrade', function () {
    blFreePlan(maxRooms: 2);
    $starter = blPlan('starter');
    [$owner, $account, [$hotel]] = blAccount([2]);
    app(Subscriptions::class)->moveToFree($account->subscription, 'trial_ended');

    plRoom($owner, $hotel, '901')->assertStatus(422)->assertJsonPath('body.reason', 'plan_limit');

    $this->travelTo(now()->addHour());
    blActivate($account, $starter);
    plRoom($owner, $hotel, '901')->assertCreated();
});

it('counts every hotel of the account but never another account\'s rooms', function () {
    blFreePlan(maxRooms: 3);
    [$owner, $account, [$hotel]] = blAccount([3]);
    blAccount([10]);

    plRoom($owner, $hotel, '901')->assertStatus(422);

    Room::where('hotel_id', $hotel->id)->first()->delete();
    plRoom($owner, $hotel, '901')->assertCreated();
});

it('refuses setup batches past the limit as a whole', function () {
    blFreePlan(maxRooms: 3);
    [$owner, , [$hotel]] = blAccount([0]);

    $body = [
        'answers' => ['property_type' => 'hotel', 'size' => 'from_21_to_80', 'facilities' => []],
        'preset' => 'city_hotel',
        'rooms' => [['key' => 'room_type.standard_double', 'count' => 3], ['key' => 'room_type.twin', 'count' => 2]],
        'numbering' => ['format' => 'automatic'],
    ];

    hsCall($owner, 'POST', '/api/hotel-setup', $body)
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'plan_limit');

    expect(Room::where('hotel_id', $hotel->id)->count())->toBe(0);
});

it('tells the advisor the limit instead of creating the room', function () {
    blFreePlan(maxRooms: 1);
    [$owner, , [$hotel]] = blAccount([1]);

    $reply = (string) (new CreateRoomTool($hotel))->handle(new Request(['room_number' => '777', 'room_type' => 'Std']));

    expect($reply)->toContain('Nothing was created')
        ->and(Room::where('hotel_id', $hotel->id)->count())->toBe(1);
});

it('holds hotels to the limit: trial reason on a trial, plan reason on Free', function () {
    blFreePlan(maxHotels: 1, maxRooms: null);
    [, $trial] = blAccount();
    [, $free] = blAccount();
    app(Subscriptions::class)->moveToFree($free->subscription, 'trial_ended');

    foreach ([[$trial, 'trial_hotel_limit'], [$free, 'plan_limit']] as [$account, $reason]) {
        blSuperAdmin()->postJson("/api/superadmin/accounts/{$account->id}/hotels", ['name' => 'Second', 'slug' => 'second-'.Str::random(6), 'city' => 'Cairo'])
            ->assertStatus(422)->assertJsonPath('body.reason', $reason);
    }
});

it('keeps rooms usable when the limit is lowered below them (FR-015b)', function () {
    [$owner, $account, [$hotel]] = blAccount([5]);
    Subscription::query()->where('hotel_group_id', $account->id)->update(['trial_room_limit' => 2]);

    blCall($owner, 'GET', '/api/room')->assertOk();
    blCall($owner, 'PUT', '/api/room/'.Room::where('hotel_id', $hotel->id)->value('id'), ['floor' => '3'])->assertOk();
    plRoom($owner, $hotel, '901')->assertStatus(422);
});

it('lets a super admin set a trial\'s room limit', function () {
    [, $account] = blAccount();

    blSuperAdmin()->putJson("/api/superadmin/accounts/{$account->id}/subscription/trial-hotel-limit", ['room_limit' => 50, 'reason' => 'Bigger pilot'])
        ->assertOk()->assertJsonPath('body.trial.room_limit', 50);

    blSuperAdmin()->putJson("/api/superadmin/accounts/{$account->id}/subscription/trial-hotel-limit", ['room_limit' => null, 'reason' => 'No cap'])
        ->assertOk()->assertJsonPath('body.trial.room_limit', null);
});

it('keeps a paid account over Free\'s limits off Free (FR-015a)', function () {
    blFreePlan(maxRooms: 30);
    [$owner, $account] = blAccount([45]);
    $subscription = blActivate($account, blPlan('starter'));
    $free = Plan::query()->freeFallback()->firstOrFail();

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $free->id])
        ->assertStatus(422)->assertJsonPath('body.reason', 'plan_limit')->assertJsonPath('body.limit', 'rooms');

    app(Subscriptions::class)->cancel($subscription);
    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    expect($subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED);
});

it('shows the limits and what is used on the subscription', function () {
    blFreePlan(maxRooms: 30);
    [$owner] = blAccount([12]);

    blCall($owner, 'GET', '/api/subscription')->assertOk()
        ->assertJsonPath('body.limits.rooms', ['max' => 30, 'current' => 12])
        ->assertJsonPath('body.limits.hotels', ['max' => 1, 'current' => 1]);
});

it('counts the rooms a hotel brings when it is moved in or restored (review)', function () {
    blFreePlan(maxHotels: 2, maxRooms: 30);
    [, $free, [$freeHotel]] = blAccount([20]);
    app(Subscriptions::class)->moveToFree($free->subscription, 'trial_ended');
    $big = Hotel::create(['name' => 'Big', 'slug' => 'big-'.Str::random(6), 'currency' => 'EGP']);
    avRooms($big, avType($big, 'Std'), 15);

    blSuperAdmin()->putJson("/api/superadmin/hotels/{$big->id}", ['hotel_group_id' => $free->id])
        ->assertStatus(422)->assertJsonPath('body.reason', 'plan_limit')->assertJsonPath('body.limit', 'rooms');

    avRooms($second = Hotel::create(['name' => 'Gone', 'slug' => 'gone-'.Str::random(6), 'currency' => 'EGP', 'hotel_group_id' => $free->id]), avType($second, 'Std'), 15);
    $second->delete();

    blSuperAdmin()->postJson("/api/superadmin/accounts/{$free->id}/hotels", ['name' => 'Gone', 'slug' => $second->slug, 'city' => 'Cairo'])
        ->assertStatus(422)->assertJsonPath('body.limit', 'rooms');
});

it('refuses any plan whose limits the account is over, and migrates only those who fit (FR-015a)', function () {
    $catalogue = app(PlanCatalogue::class);
    $small = $catalogue->createPlan([
        'code' => 'small', 'name' => 'Small', 'currency' => 'EGP', 'included_credits' => 10,
        'credit_rate_set_id' => blRates()->id,
        'bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 10_000]],
        'max_rooms' => 20,
    ]);
    $catalogue->publishVersion($small->versions()->first());
    [$owner, $account] = blAccount([45]);
    blActivate($account, blPlan('starter'));

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $small->id])
        ->assertStatus(422)->assertJsonPath('body.reason', 'plan_limit');

    $v1 = blFreePlan(maxRooms: 30);
    [, $fits] = blAccount([10]);
    [, $over] = blAccount([25]);
    app(Subscriptions::class)->moveToFree($fits->subscription, 'trial_ended');
    app(Subscriptions::class)->moveToFree($over->subscription, 'trial_ended');

    $catalogue->publishVersion($catalogue->createVersion($v1->plan, ['max_rooms' => 20]));

    expect($fits->subscription->fresh()->migrate_to_plan_version_id)->not->toBeNull()
        ->and($over->subscription->fresh()->migrate_to_plan_version_id)->toBeNull();
});
