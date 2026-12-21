<?php

use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\User;
use App\Services\Billing\PlanLimits;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034, US7-4/5 and FR-018a: custom deals for one account, the owner
| locked out of self-serve changes while they apply, and trial extensions.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function ctAdmin($test)
{
    return $test->withHeaders(apiHeaders())->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum');
}

const CT_PRICE = 80_000;

it('applies custom terms to one account only (US7-4)', function () {
    $version = blPlan('starter', 100_000);
    [, $custom] = blAccount();
    [, $standard] = blAccount();
    $customSub = blActivate($custom, $version);
    $standardSub = blActivate($standard, $version);

    ctAdmin($this)->putJson("/api/superadmin/accounts/{$custom->id}/subscription/custom-terms", [
        'price_minor' => CT_PRICE, 'included_credits' => 5000, 'reason' => 'Launch partner',
    ])->assertOk()->assertJsonPath('body.has_custom_terms', true)->assertJsonPath('body.terms.custom', true);

    $this->travelTo($customSub->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    expect($customSub->fresh()->currentPeriod->order->net_minor)->toBe(80_000)
        ->and($customSub->fresh()->currentPeriod->included_credits)->toBe(5000)
        ->and($standardSub->fresh()->currentPeriod->order->net_minor)->toBe(100_000);
});

it('drives the next order and the limits from a custom price, hotel limit and unlimited rooms (Q14)', function () {
    [, $account, [$hotel]] = blAccount([10, 20]);
    $subscription = blActivate($account, blPlan('starter', 100_000, maxHotels: 3, maxRooms: 50));

    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", [
        'price_minor' => 600_000, 'max_hotels' => 5, 'max_rooms_per_hotel' => null, 'included_credits' => 8000, 'reason' => 'Group deal',
    ])->assertOk()->assertJsonPath('body.terms.price_minor', 600_000);

    $terms = $subscription->fresh()->terms;
    expect($terms)->toMatchArray(['price_minor' => 600_000, 'max_hotels' => 5, 'included_credits' => 8000])
        ->and($terms['max_rooms_per_hotel'])->toBeNull();

    $limits = app(PlanLimits::class);
    $limits->assertCanAddRooms($hotel, 500);
    foreach (range(1, 3) as $n) {
        ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/hotels", ['name' => "Extra {$n}", 'slug' => "extra-{$n}-".uniqid(), 'city' => 'Cairo'])->assertCreated();
    }
    ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/hotels", ['name' => 'Sixth', 'slug' => 'sixth-'.uniqid(), 'city' => 'Cairo'])
        ->assertStatus(422)->assertJsonPath('body.limit', 'hotels')->assertJsonPath('body.max', 5);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    expect($subscription->fresh()->currentPeriod->order->net_minor)->toBe(600_000)
        ->and($subscription->fresh()->currentPeriod->included_credits)->toBe(8000);
});

it('keeps the plan\'s value for a field left out, and reads an explicit null limit as unlimited', function () {
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter', 100_000, maxHotels: 3, maxRooms: 50));

    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['price_minor' => 90_000, 'reason' => 'Price only'])->assertOk();
    expect($subscription->fresh()->terms)->toMatchArray(['price_minor' => 90_000, 'max_hotels' => 3, 'max_rooms_per_hotel' => 50]);

    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['max_hotels' => null, 'reason' => 'No hotel cap'])->assertOk();
    $terms = $subscription->fresh()->terms;
    expect($terms['max_hotels'])->toBeNull()
        ->and($terms['max_rooms_per_hotel'])->toBe(50)
        ->and($terms['price_minor'])->toBe(100_000);
});

it('accepts a limit below what the account holds', function () {
    [, $account] = blAccount([5, 5, 5]);
    $subscription = blActivate($account, blPlan('starter'));

    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['max_hotels' => 1, 'max_rooms_per_hotel' => 2, 'reason' => 'Shrinking deal'])->assertOk();

    expect($subscription->fresh()->terms)->toMatchArray(['max_hotels' => 1, 'max_rooms_per_hotel' => 2]);
});

it('refuses a price above zero on a Free account, and the retired bands', function () {
    blFreePlan();
    [, $account] = blAccount();
    app(Subscriptions::class)->moveToFree($account->subscription, 'trial_ended');

    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['price_minor' => 1_000, 'reason' => 'Paid Free'])->assertStatus(422);
    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 1]], 'reason' => 'Old'])->assertStatus(422);
    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['price_minor' => 0, 'included_credits' => 250, 'reason' => 'More credits'])->assertOk();

    expect($account->subscription->fresh()->terms['price_minor'])->toBe(0);
});

it('locks the owner out of self-serve changes while custom terms apply (FR-018a)', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('starter'));
    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['price_minor' => CT_PRICE, 'reason' => 'Deal'])->assertOk();

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('pro', 300_000)->plan_id])
        ->assertStatus(409)
        ->assertJsonPath('body.reason', 'custom_terms');
    blCall($owner, 'DELETE', '/api/subscription/scheduled-change')->assertStatus(409);
    blCall($owner, 'GET', '/api/subscription')->assertOk()->assertJsonPath('body.can_change_plan', false);
    blCall($owner, 'POST', '/api/subscription/cancel')->assertOk();
});

it('returns to the plan terms when custom terms are removed', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('starter'));
    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['price_minor' => CT_PRICE, 'reason' => 'Deal'])->assertOk();

    ctAdmin($this)->deleteJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['reason' => 'Ended'])
        ->assertOk()->assertJsonPath('body.has_custom_terms', false);

    blCall($owner, 'GET', '/api/subscription')->assertJsonPath('body.can_change_plan', true);
});

it('extends a trial, only forward and only in a trial (US7-5)', function () {
    [, $account] = blAccount();
    $end = $account->subscription->trial_ends_at;

    ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/subscription/extend-trial", ['ends_at' => $end->copy()->subDay()->toIso8601String(), 'reason' => 'x'])
        ->assertStatus(422);
    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();
    $this->withHeaders(apiHeaders())->actingAs($superAdmin, 'sanctum')
        ->postJson("/api/superadmin/accounts/{$account->id}/subscription/extend-trial", ['ends_at' => $end->copy()->addDays(7)->toIso8601String(), 'reason' => 'Busy season'])
        ->assertOk()
        ->assertJsonPath('body.trial.days_remaining', 21);

    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.trial_extended', 'actor_id' => $superAdmin->id]);

    blActivate($account, blPlan('starter'));
    ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/subscription/extend-trial", ['ends_at' => now()->addMonth()->toIso8601String(), 'reason' => 'x'])
        ->assertStatus(422);
});

it('records adjustments and voids on an account', function () {
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));
    $order = $subscription->currentPeriod->order;

    ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/orders/adjustments", ['voids_order_id' => $order->id, 'reason' => 'Goodwill'])
        ->assertCreated()->assertJsonPath('body.net_minor', -$order->net_minor);
    ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/orders/adjustments", ['voids_order_id' => $order->id, 'reason' => 'Again'])
        ->assertStatus(409);
    ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/orders/adjustments", ['net_minor' => 5_000, 'reason' => 'Setup fee'])
        ->assertCreated()->assertJsonPath('body.total_minor', 5_700);
});

it('clears custom terms when a super admin upgrades the account to a plan', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('starter', 100_000));
    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['included_credits' => 9, 'reason' => 'Deal'])->assertOk();

    ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/subscription/plan", [
        'plan_version_id' => blPlan('pro', 300_000)->id,
    ])->assertOk()->assertJsonPath('body.has_custom_terms', false);

    blCall($owner, 'GET', '/api/subscription')->assertJsonPath('body.can_change_plan', true);
});
