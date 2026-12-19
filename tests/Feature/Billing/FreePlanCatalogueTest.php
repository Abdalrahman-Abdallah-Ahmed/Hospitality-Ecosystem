<?php

use App\Enums\AiFeature;
use App\Models\Plan;
use App\Services\Billing\PlanCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 044, FR-001 to FR-004: plan versions name their AI features and hotel
| and room limits, one zero-priced plan is the Free fallback, and paid plans
| keep every feature with no limits.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('gives paid plans every AI feature and no limits by default (FR-004)', function () {
    $version = blPlan('starter');

    expect($version->ai_features)->toBe(AiFeature::values())
        ->and($version->max_hotels)->toBeNull()
        ->and($version->max_rooms)->toBeNull();
});

it('stores the new fields and copies them into the next version (FR-001)', function () {
    $plan = blSuperAdmin()->postJson('/api/superadmin/plans', [
        'code' => 'lite', 'name' => 'Lite', 'currency' => 'EGP', 'included_credits' => 50,
        'credit_rate_set_id' => blRates()->id,
        'bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 50_000]],
        'ai_features' => ['concierge', 'insights'], 'max_hotels' => 2, 'max_rooms' => 40,
    ])->assertCreated()->json('body');

    expect($plan['versions'][0])->toMatchArray(['ai_features' => ['concierge', 'insights'], 'max_hotels' => 2, 'max_rooms' => 40]);

    $next = blSuperAdmin()->postJson("/api/superadmin/plans/{$plan['id']}/versions", ['included_credits' => 60])
        ->assertCreated()->json('body.versions.1');
    expect($next)->toMatchArray(['ai_features' => ['concierge', 'insights'], 'max_hotels' => 2, 'max_rooms' => 40, 'included_credits' => 60]);

    // An explicit null lifts a limit rather than copying it.
    $lifted = blSuperAdmin()->postJson("/api/superadmin/plans/{$plan['id']}/versions", ['max_rooms' => null])
        ->assertCreated()->json('body.versions.2');
    expect($lifted['max_rooms'])->toBeNull()->and($lifted['max_hotels'])->toBe(2);
});

it('refuses unknown features, duplicates and zero limits', function (array $payload) {
    $plan = blPlan('starter')->plan;

    blSuperAdmin()->postJson("/api/superadmin/plans/{$plan->id}/versions", $payload)->assertStatus(422);
})->with([
    'unknown feature' => [['ai_features' => ['teleport']]],
    'duplicate feature' => [['ai_features' => ['concierge', 'concierge']]],
    'zero hotels' => [['max_hotels' => 0]],
    'zero rooms' => [['max_rooms' => 0]],
]);

it('marks one plan as the Free fallback and only one (FR-002)', function () {
    $first = blFreePlan()->plan;

    $catalogue = app(PlanCatalogue::class);
    $second = $catalogue->createPlan([
        'code' => 'free2', 'name' => 'Free 2', 'currency' => 'EGP', 'included_credits' => 10,
        'credit_rate_set_id' => blRates()->id,
        'bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 0]],
    ]);
    $catalogue->publishVersion($second->versions()->first());

    blSuperAdmin()->putJson("/api/superadmin/plans/{$second->id}", ['is_free_fallback' => true])
        ->assertOk()->assertJsonPath('body.is_free_fallback', true);

    expect($first->fresh()->is_free_fallback)->toBeFalse()
        ->and(Plan::query()->freeFallback()->pluck('id')->all())->toBe([$second->id])
        ->and($catalogue->freeFallback()->plan_id)->toBe($second->id);
});

it('refuses to mark a priced plan, or to give the Free plan a priced version', function () {
    $paid = blPlan('starter')->plan;
    blSuperAdmin()->putJson("/api/superadmin/plans/{$paid->id}", ['is_free_fallback' => true])->assertStatus(422);
    expect($paid->fresh()->is_free_fallback)->toBeFalse();

    $free = blFreePlan()->plan;
    blSuperAdmin()->postJson("/api/superadmin/plans/{$free->id}/versions", [
        'bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 1]],
    ])->assertStatus(422);
});

it('shows the plan terms to the hotel, with whether it is the Free plan', function () {
    blPlan('starter');
    blFreePlan();
    [$owner] = blAccount();

    $plans = collect(blCall($owner, 'GET', '/api/plans')->assertOk()->json('body.data'))->keyBy('code');

    expect($plans['free'])->toMatchArray(['is_free' => true, 'ai_features' => ['concierge'], 'max_hotels' => 1, 'max_rooms' => 30])
        ->and($plans['starter'])->toMatchArray(['is_free' => false, 'ai_features' => AiFeature::values(), 'max_hotels' => null, 'max_rooms' => null]);
});

it('refuses to migrate subscribers between the Free plan and a paid plan (review)', function () {
    $free = blFreePlan();
    $paid = blPlan('starter');

    blSuperAdmin()->postJson("/api/superadmin/plans/{$free->plan_id}/versions/{$free->id}/migrate", ['to_version_id' => $paid->id])->assertStatus(422);
    blSuperAdmin()->postJson("/api/superadmin/plans/{$paid->plan_id}/versions/{$paid->id}/migrate", ['to_version_id' => $free->id])->assertStatus(422);
});
