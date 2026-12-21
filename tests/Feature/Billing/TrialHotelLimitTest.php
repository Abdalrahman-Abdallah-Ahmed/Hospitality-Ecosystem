<?php

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034, US1-5/6 and FR-015a: a trial account holds one hotel unless a
| super admin raises the limit. Owners cannot add hotels today, so the limit
| is enforced on the super-admin route (research R10).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function tlSuperAdmin($test)
{
    return $test->withHeaders(apiHeaders())->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum');
}

function tlAddHotel($test, string $accountId, string $name)
{
    return tlSuperAdmin($test)->postJson("/api/superadmin/accounts/{$accountId}/hotels", ['name' => $name, 'slug' => Str::slug($name).'-'.uniqid(), 'city' => 'Cairo']);
}

it('refuses a second hotel on a trial account (US1-5)', function () {
    [, $account] = blAccount();

    tlAddHotel($this, $account->id, 'Second')
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'trial_hotel_limit')
        // Spec 045, FR-015: the same breach shape as every other limit refusal.
        ->assertJsonPath('body.limit', 'hotels')
        ->assertJsonPath('body.max', 1)
        ->assertJsonPath('body.current', 1)
        ->assertJsonPath('body.hotel', null);

    expect(Hotel::where('hotel_group_id', $account->id)->count())->toBe(1);
});

it('allows hotels up to a raised limit (US1-6)', function () {
    [, $account] = blAccount();

    tlSuperAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/trial-hotel-limit", [
        'limit' => 3,
        'reason' => 'Group pilot',
    ])->assertOk()->assertJsonPath('body.trial.hotel_limit', 3);

    tlAddHotel($this, $account->id, 'Second')->assertCreated();
    tlAddHotel($this, $account->id, 'Third')->assertCreated();
    tlAddHotel($this, $account->id, 'Fourth')->assertStatus(422);
});

it('stops applying the limit once the subscription is active', function () {
    [, $account] = blAccount();
    blActivate($account, blPlan('starter'));

    tlAddHotel($this, $account->id, 'Second')->assertCreated();
});

it('keeps hotels an account already holds over the limit', function () {
    [, $account] = blAccount([1, 1]);

    expect(Hotel::where('hotel_group_id', $account->id)->count())->toBe(2);
    tlAddHotel($this, $account->id, 'Third')->assertStatus(422);
});
