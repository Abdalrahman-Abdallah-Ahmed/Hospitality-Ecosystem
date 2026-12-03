<?php

use App\Enums\MeterFeature;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\CreditBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 035, US4: admins see the balance, history and usage in credits, only
| for the hotels they reach, and never any cost.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** An account with two hotels and usage in both: [owner, account, hotelA, hotelB]. */
function cvAccount(): array
{
    crRates(['ai_messages' => 1, 'recommendations_generated' => 2]);
    [$owner, $account, [$a, $b]] = blAccount([10, 10]);

    crMeter($a, MeterFeature::AI_MESSAGES, 30);
    crMeter($b, MeterFeature::AI_MESSAGES, 10);
    crMeter($b, MeterFeature::RECOMMENDATIONS_GENERATED, 5);

    return [$owner, $account, $a, $b];
}

it('shows the owner the balance and usage per action and per hotel, adding up (US4 independent test)', function () {
    [$owner, , $a, $b] = cvAccount();

    blCall($owner, 'GET', '/api/credits')->assertOk()
        ->assertJsonPath('body.balance', 150)
        ->assertJsonPath('body.plan_credits.source', 'trial')
        ->assertJsonPath('body.period.used', 50)
        ->assertJsonCount(2, 'body.onboarding');

    $usage = blCall($owner, 'GET', '/api/credits/usage')->assertOk()->json('body');

    expect($usage['total'])->toBe(50)
        ->and(collect($usage['by_action'])->pluck('credits', 'feature_code')->all())->toBe(['ai_messages' => 40, 'recommendations_generated' => 10])
        ->and(collect($usage['by_hotel'])->pluck('credits', 'hotel_id')->all())->toBe([$a->id => 30, $b->id => 20])
        ->and($usage['complete'])->toBeTrue();
});

it('pages the history, newest first, filterable by kind', function () {
    [$owner] = cvAccount();

    $entries = blCall($owner, 'GET', '/api/credits/entries?filter[kind]=debit&per_page=2')->assertOk()->json('body');

    expect($entries['data'])->toHaveCount(2)
        ->and($entries['meta']['total'])->toBe(3)
        ->and(collect($entries['data'])->pluck('kind')->unique()->all())->toBe(['debit']);
});

it('hides another hotel from an admin who does not reach it (US4-4)', function () {
    [, $account, $a, $b] = cvAccount();
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $a->id]);

    $balance = blCall($admin, 'GET', '/api/credits')->assertOk()->json('body');
    $usage = blCall($admin, 'GET', '/api/credits/usage')->assertOk()->json('body');
    $entries = blCall($admin, 'GET', '/api/credits/entries')->assertOk()->json('body.data');

    expect($balance['balance'])->toBe(150)
        ->and(collect($balance['onboarding'])->pluck('hotel_id')->all())->toBe([$a->id])
        ->and($usage['total'])->toBe(30)
        ->and($usage['complete'])->toBeFalse()
        ->and(collect($entries)->pluck('hotel_id')->filter()->unique()->values()->all())->toBe([$a->id]);
});

it('refuses employees whatever their role (US4-5)', function () {
    [, , $a] = cvAccount();
    $employee = employeeWithPermissions($a, Permission::cases());

    foreach (['/api/credits', '/api/credits/entries', '/api/credits/usage', '/api/topup-packs'] as $uri) {
        blCall($employee, 'GET', $uri)->assertForbidden();
    }
});

it('shows no provider cost, rate or exchange rate on any credit screen (FR-029, SC-006)', function () {
    [$owner] = cvAccount();

    foreach (['/api/credits', '/api/credits/entries', '/api/credits/usage'] as $uri) {
        $json = strtolower(blCall($owner, 'GET', $uri)->assertOk()->getContent());

        expect($json)->not->toMatch('/"[a-z_]*(cost|usd|exchange|rate)[a-z_]*"\s*:/');
    }
});

it('never shows one account another account\'s credits', function () {
    [$owner] = cvAccount();
    [$other, , [$otherHotel]] = blAccount();
    crMeter($otherHotel, MeterFeature::AI_MESSAGES, 7);

    $entries = blCall($other, 'GET', '/api/credits/entries')->assertOk()->json('body.data');

    expect(collect($entries)->pluck('hotel_id')->filter()->unique()->values()->all())->toBe([$otherHotel->id])
        ->and(blCall($other, 'GET', '/api/credits/usage')->json('body.total'))->toBe(7)
        ->and(blCall($owner, 'GET', '/api/credits/usage')->json('body.total'))->toBe(50);
});

it('answers usage for an account with no period yet', function () {
    [$owner, $account] = cvAccount();
    CreditBalance::query()->whereKey($account->id)->update(['period_key' => null, 'period_started_at' => null]);

    blCall($owner, 'GET', '/api/credits/usage')->assertOk()->assertJsonPath('body.total', 50);
});
