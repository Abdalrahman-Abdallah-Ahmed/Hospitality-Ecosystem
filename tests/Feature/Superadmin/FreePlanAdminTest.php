<?php

use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/*
| Spec 044, User Story 5: the super admin sets the Free plan's terms like any
| plan's, and sees Free accounts apart from trial and paying ones (FR-022,
| SC-006).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    Cache::flush();
});

it('creates, publishes and marks the Free plan through the API', function () {
    $rates = blSuperAdmin()->postJson('/api/superadmin/credit-rate-sets', ['rates' => ['ai_messages' => 1, 'whatsapp_outbound' => 0]])->json('body.id');
    blSuperAdmin()->postJson("/api/superadmin/credit-rate-sets/{$rates}/publish")->assertOk();

    $plan = blSuperAdmin()->postJson('/api/superadmin/plans', [
        'code' => 'free', 'name' => 'Free', 'currency' => 'EGP', 'included_credits' => 100,
        'credit_rate_set_id' => $rates,
        'bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 0]],
        'ai_features' => ['concierge'], 'max_hotels' => 1, 'max_rooms' => 30,
    ])->assertCreated()->json('body');

    blSuperAdmin()->postJson("/api/superadmin/plans/{$plan['id']}/versions/{$plan['versions'][0]['id']}/publish")->assertOk();
    blSuperAdmin()->putJson("/api/superadmin/plans/{$plan['id']}", ['is_free_fallback' => true])
        ->assertOk()
        ->assertJsonPath('body.is_free_fallback', true)
        ->assertJsonPath('body.versions.0.ai_features', ['concierge'])
        ->assertJsonPath('body.versions.0.max_rooms', 30);
});

it('filters accounts on Free and counts them apart, with upgrades from Free (SC-006)', function () {
    blFreePlan();
    $starter = blPlan('starter');
    blAccount();                                                     // trial
    [, $free] = blAccount();
    [, $upgraded] = blAccount();
    app(Subscriptions::class)->moveToFree($free->subscription, 'trial_ended');
    app(Subscriptions::class)->moveToFree($upgraded->subscription, 'trial_ended');

    $this->travelTo(now()->addHour());
    blActivate($upgraded, $starter);

    $ids = collect(blSuperAdmin()->getJson('/api/superadmin/accounts?filter[subscription_state]=free')->assertOk()->json('body.data'))->pluck('id');
    expect($ids->all())->toBe([$free->id]);

    $counts = blSuperAdmin()->getJson('/api/superadmin/dashboard/counts')->assertOk()->json('body');
    expect($counts['subscriptions'])->toMatchArray(['trial' => 1, 'free' => 1, 'active' => 1])
        ->and($counts['upgraded_from_free'])->toBe(1);
});
