<?php

use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\User;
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

const CT_BANDS = [
    ['min_rooms' => 0, 'max_rooms' => 30, 'fee_minor' => 80_000],
    ['min_rooms' => 31, 'max_rooms' => null, 'fee_minor' => 150_000],
];

it('applies custom terms to one account only (US7-4)', function () {
    $version = blPlan('starter', [100_000, 1, 1]);
    [, $custom] = blAccount();
    [, $standard] = blAccount();
    $customSub = blActivate($custom, $version);
    $standardSub = blActivate($standard, $version);

    ctAdmin($this)->putJson("/api/superadmin/accounts/{$custom->id}/subscription/custom-terms", [
        'bands' => CT_BANDS, 'included_credits' => 5000, 'reason' => 'Launch partner',
    ])->assertOk()->assertJsonPath('body.has_custom_terms', true)->assertJsonPath('body.terms.custom', true);

    $this->travelTo($customSub->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    expect($customSub->fresh()->currentPeriod->order->net_minor)->toBe(80_000)
        ->and($customSub->fresh()->currentPeriod->included_credits)->toBe(5000)
        ->and($standardSub->fresh()->currentPeriod->order->net_minor)->toBe(100_000);
});

it('locks the owner out of self-serve changes while custom terms apply (FR-018a)', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('starter'));
    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['bands' => CT_BANDS, 'reason' => 'Deal'])->assertOk();

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('pro', [300_000, 1, 1])->plan_id])
        ->assertStatus(409)
        ->assertJsonPath('body.reason', 'custom_terms');
    blCall($owner, 'DELETE', '/api/subscription/scheduled-change')->assertStatus(409);
    blCall($owner, 'GET', '/api/subscription')->assertOk()->assertJsonPath('body.can_change_plan', false);
    blCall($owner, 'POST', '/api/subscription/cancel')->assertOk();
});

it('returns to the plan terms when custom terms are removed', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('starter'));
    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['bands' => CT_BANDS, 'reason' => 'Deal'])->assertOk();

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
    blActivate($account, blPlan('starter', [100_000, 1, 1]));
    ctAdmin($this)->putJson("/api/superadmin/accounts/{$account->id}/subscription/custom-terms", ['included_credits' => 9, 'reason' => 'Deal'])->assertOk();

    ctAdmin($this)->postJson("/api/superadmin/accounts/{$account->id}/subscription/plan", [
        'plan_version_id' => blPlan('pro', [300_000, 1, 1])->id,
    ])->assertOk()->assertJsonPath('body.has_custom_terms', false);

    blCall($owner, 'GET', '/api/subscription')->assertJsonPath('body.can_change_plan', true);
});
