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
| Spec 044, User Story 4, with the rooms limit per hotel since spec 045: a trial
| and the Free plan hold at most Free's hotels, and each hotel at most its rooms
| (FR-014, FR-015); a paid account over them cannot move to Free (FR-015a);
| rooms already there stay usable (FR-015b).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function plRoom(User $user, Hotel $hotel, string $number)
{
    return spRequest(test(), $user, 'POST', '/api/room', ['hotel_id' => $hotel->id, 'room_number' => $number, 'room_type_id' => roomTypeIdFor($hotel)], ['X-Hotel-Id' => $hotel->id]);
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

it('counts each hotel\'s own rooms, never the account\'s or another account\'s (Q5)', function () {
    blFreePlan(maxHotels: 5, maxRooms: 3);
    [$owner, $account, [$full, $roomy]] = blAccount([3, 1]);
    blAccount([10]);

    plRoom($owner, $full, '901')
        ->assertStatus(422)
        ->assertJsonPath('body.limit', 'rooms')
        ->assertJsonPath('body.current', 3)
        ->assertJsonPath('body.hotel.id', $full->id);
    plRoom($owner, $roomy, '901')->assertCreated();
    plRoom($owner, $roomy, '902')->assertCreated();
    plRoom($owner, $roomy, '903')->assertStatus(422)->assertJsonPath('body.hotel.id', $roomy->id);

    Room::where('hotel_id', $full->id)->first()->delete();
    plRoom($owner, $full, '901')->assertCreated();
});

it('refuses setup batches past the limit as a whole, counting only that hotel (Q6)', function () {
    blFreePlan(maxHotels: 5, maxRooms: 3);
    [$owner, , [$hotel]] = blAccount([0, 3]);

    $body = [
        'answers' => ['property_type' => 'hotel', 'size' => 'from_21_to_80', 'facilities' => []],
        'preset' => 'city_hotel',
        'rooms' => [['key' => 'room_type.standard_double', 'count' => 3], ['key' => 'room_type.twin', 'count' => 2]],
        'numbering' => ['format' => 'automatic'],
    ];

    hsCall($owner, 'POST', '/api/hotel-setup', $body)
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'plan_limit')
        ->assertJsonPath('body.hotel.id', $hotel->id);

    expect(Room::where('hotel_id', $hotel->id)->count())->toBe(0);
});

it('tells the advisor the limit instead of creating the room, hotel by hotel (Q6)', function () {
    blFreePlan(maxHotels: 5, maxRooms: 3);
    [, , [$full, $roomy]] = blAccount([3, 1]);

    $reply = (string) (new CreateRoomTool($full))->handle(new Request(['room_number' => '777', 'room_type' => 'Std']));

    expect($reply)->toContain('Nothing was created')
        ->and(Room::where('hotel_id', $full->id)->count())->toBe(3);

    (new CreateRoomTool($roomy))->handle(new Request(['room_number' => '778', 'room_type' => 'Std']));
    expect(Room::where('hotel_id', $roomy->id)->count())->toBe(2);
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

it('shows the limits and what each hotel holds on the subscription', function () {
    blFreePlan(maxRooms: 30);
    [$owner, , [$a, $b]] = blAccount([12, 0]);

    $limits = blCall($owner, 'GET', '/api/subscription')->assertOk()
        ->assertJsonPath('body.limits.hotels', ['max' => 1, 'current' => 2])
        ->assertJsonPath('body.limits.rooms_per_hotel.max', 30)
        ->json('body.limits');

    expect($limits)->not->toHaveKey('rooms')
        ->and($limits['rooms_per_hotel']['hotels'])->toBe([
            ['id' => $a->id, 'name' => $a->name, 'current' => 12],
            ['id' => $b->id, 'name' => $b->name, 'current' => 0],
        ]);
});

it('checks the rooms a hotel brings when it is moved in or restored, against the per-hotel limit (Q7)', function () {
    blFreePlan(maxHotels: 5, maxRooms: 20);
    [, $free] = blAccount([18]);
    app(Subscriptions::class)->moveToFree($free->subscription, 'trial_ended');
    $big = Hotel::create(['name' => 'Big', 'slug' => 'big-'.Str::random(6), 'currency' => 'EGP']);
    avRooms($big, avType($big, 'Std'), 25);
    $small = Hotel::create(['name' => 'Small', 'slug' => 'small-'.Str::random(6), 'currency' => 'EGP']);
    avRooms($small, avType($small, 'Std'), 15);

    blSuperAdmin()->putJson("/api/superadmin/hotels/{$big->id}", ['hotel_group_id' => $free->id])
        ->assertStatus(422)->assertJsonPath('body.reason', 'plan_limit')->assertJsonPath('body.limit', 'rooms')
        ->assertJsonPath('body.current', 25)->assertJsonPath('body.hotel.name', 'Big');

    // 18 + 15 rooms in the account is more than 20, but no hotel is.
    blSuperAdmin()->putJson("/api/superadmin/hotels/{$small->id}", ['hotel_group_id' => $free->id])->assertOk();

    avRooms($gone = Hotel::create(['name' => 'Gone', 'slug' => 'gone-'.Str::random(6), 'currency' => 'EGP', 'hotel_group_id' => $free->id]), avType($gone, 'Std'), 25);
    $gone->delete();

    blSuperAdmin()->postJson("/api/superadmin/accounts/{$free->id}/hotels", ['name' => 'Gone', 'slug' => $gone->slug, 'city' => 'Cairo'])
        ->assertStatus(422)->assertJsonPath('body.limit', 'rooms')->assertJsonPath('body.hotel.name', 'Gone');
});

it('refuses any plan whose limits the account is over, and migrates only those who fit (FR-015a)', function () {
    $catalogue = app(PlanCatalogue::class);
    $small = $catalogue->createPlan([
        'code' => 'small', 'name' => 'Small', 'currency' => 'EGP', 'included_credits' => 10,
        'credit_rate_set_id' => blRates()->id,
        'price_minor' => 10_000,
        'max_rooms_per_hotel' => 20,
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

    $catalogue->publishVersion($catalogue->createVersion($v1->plan, ['max_rooms_per_hotel' => 20]));

    expect($fits->subscription->fresh()->migrate_to_plan_version_id)->not->toBeNull()
        ->and($over->subscription->fresh()->migrate_to_plan_version_id)->toBeNull();
});
