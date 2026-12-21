<?php

use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\CreditRateSet;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034, US7: the super-admin catalogue. Editing a published plan makes a new
| version, existing subscribers keep theirs until migrated, retired plans are
| not offered.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function pcatAdmin($test)
{
    return $test->withHeaders(apiHeaders())->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum');
}

const PCAT_PRICE = 100_000;

it('creates, versions and publishes a plan through the API', function () {
    $rates = pcatAdmin($this)->postJson('/api/superadmin/credit-rate-sets', ['rates' => ['ai_messages' => 1, 'whatsapp_outbound' => 0]])
        ->assertCreated()->json('body.id');
    pcatAdmin($this)->postJson("/api/superadmin/credit-rate-sets/{$rates}/publish")->assertOk();

    $plan = pcatAdmin($this)->postJson('/api/superadmin/plans', [
        'code' => 'starter', 'name' => 'Starter', 'currency' => 'EGP',
        'included_credits' => 750, 'credit_rate_set_id' => $rates, 'price_minor' => PCAT_PRICE,
    ])->assertCreated()->assertJsonPath('body.status', 'draft')->json('body');

    $versionId = $plan['versions'][0]['id'];
    pcatAdmin($this)->postJson("/api/superadmin/plans/{$plan['id']}/versions/{$versionId}/publish")
        ->assertOk()
        ->assertJsonPath('body.status', 'published')
        ->assertJsonPath('body.current_version_id', $versionId);

    pcatAdmin($this)->putJson("/api/superadmin/plans/{$plan['id']}/versions/{$versionId}", ['included_credits' => 1])
        ->assertStatus(422);
});

it('refuses unpublished rate sets, bands, max_rooms and a negative price', function () {
    $draft = CreditRateSet::create(['version' => 9, 'rates' => ['ai_messages' => 1]]);

    pcatAdmin($this)->postJson('/api/superadmin/plans', [
        'code' => 'x', 'name' => 'X', 'currency' => 'EGP', 'included_credits' => 1,
        'credit_rate_set_id' => $draft->id, 'price_minor' => PCAT_PRICE,
    ])->assertStatus(422);

    blPlan('seed');
    $published = CreditRateSet::whereNotNull('published_at')->first();

    pcatAdmin($this)->postJson('/api/superadmin/plans', [
        'code' => 'y', 'name' => 'Y', 'currency' => 'EGP', 'included_credits' => 1,
        'credit_rate_set_id' => $published->id,
        'price_minor' => -1,
    ])->assertStatus(422);

    // The retired fields fail loudly instead of being ignored (spec 045).
    foreach (['bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 1]], 'max_rooms' => 30] as $field => $value) {
        pcatAdmin($this)->postJson('/api/superadmin/plans', [
            'code' => 'z', 'name' => 'Z', 'currency' => 'EGP', 'included_credits' => 1,
            'credit_rate_set_id' => $published->id, 'price_minor' => 1, $field => $value,
        ])->assertStatus(422)->assertJsonValidationErrors([$field]);
    }

    pcatAdmin($this)->postJson('/api/superadmin/credit-rate-sets', ['rates' => ['not_a_meter' => 1]])->assertStatus(422);
});

it('creates and publishes a bundle: price, hotels, rooms per hotel, credits and features (Q15)', function () {
    $rates = blRates()->id;

    $plan = pcatAdmin($this)->postJson('/api/superadmin/plans', [
        'code' => 'growth', 'name' => 'Growth', 'currency' => 'EGP', 'included_credits' => 5000,
        'credit_rate_set_id' => $rates, 'price_minor' => 400_000, 'max_hotels' => 3, 'max_rooms_per_hotel' => 30,
        'ai_features' => ['concierge', 'insights'],
    ])->assertCreated()->json('body');

    expect($plan['versions'][0])->toMatchArray([
        'price_minor' => 400_000, 'max_hotels' => 3, 'max_rooms_per_hotel' => 30, 'included_credits' => 5000, 'ai_features' => ['concierge', 'insights'],
    ])->not->toHaveKeys(['bands', 'max_rooms']);

    pcatAdmin($this)->postJson("/api/superadmin/plans/{$plan['id']}/versions/{$plan['versions'][0]['id']}/publish")->assertOk();
    [$owner] = blAccount();

    expect(blCall($owner, 'GET', '/api/plans')->json('body.data.0'))
        ->toMatchArray(['code' => 'growth', 'price_minor' => 400_000, 'max_hotels' => 3, 'max_rooms_per_hotel' => 30]);
});

it('treats an empty limit as unlimited and a new version copies what it does not change', function () {
    $plan = pcatAdmin($this)->postJson('/api/superadmin/plans', [
        'code' => 'open', 'name' => 'Open', 'currency' => 'EGP', 'included_credits' => 10,
        'credit_rate_set_id' => blRates()->id, 'price_minor' => 1_000, 'max_hotels' => null,
    ])->assertCreated()->json('body');

    expect($plan['versions'][0]['max_hotels'])->toBeNull()->and($plan['versions'][0]['max_rooms_per_hotel'])->toBeNull();

    $next = pcatAdmin($this)->postJson("/api/superadmin/plans/{$plan['id']}/versions", ['price_minor' => 2_000])
        ->assertCreated()->json('body.versions.1');
    expect($next['price_minor'])->toBe(2_000);
});

it('refuses a price that is missing or negative, and a limit of zero', function (array $override) {
    pcatAdmin($this)->postJson('/api/superadmin/plans', [
        'code' => 'bad', 'name' => 'Bad', 'currency' => 'EGP', 'included_credits' => 1,
        'credit_rate_set_id' => blRates()->id, 'price_minor' => 1, ...$override,
    ])->assertStatus(422);
})->with([
    'no price' => [['price_minor' => null]],
    'negative price' => [['price_minor' => -5]],
    'zero hotels' => [['max_hotels' => 0]],
    'zero rooms per hotel' => [['max_rooms_per_hotel' => 0]],
]);

it('keeps an existing subscriber on its version until migrated (US7-1, US7-2, SC-005)', function () {
    [, $account] = blAccount();
    $v1 = blPlan('starter', 100_000);
    $subscription = blActivate($account, $v1);

    $v2 = pcatAdmin($this)->postJson("/api/superadmin/plans/{$v1->plan_id}/versions", ['price_minor' => 120_000])->assertCreated()->json('body.versions.1.id');
    pcatAdmin($this)->postJson("/api/superadmin/plans/{$v1->plan_id}/versions/{$v2}/publish")->assertOk();

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    expect($subscription->fresh()->currentPeriod->order->net_minor)->toBe(100_000);

    pcatAdmin($this)->postJson("/api/superadmin/plans/{$v1->plan_id}/versions/{$v1->id}/migrate", ['to_version_id' => $v2])
        ->assertOk()->assertJsonPath('body.count', 1);

    $this->travelTo($subscription->fresh()->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    expect($subscription->fresh()->currentPeriod->order->net_minor)->toBe(120_000);
});

it('stops offering a retired plan and keeps its subscribers (US7-3)', function () {
    [$owner, $account] = blAccount();
    $version = blPlan('old');
    blActivate($account, $version);

    pcatAdmin($this)->postJson("/api/superadmin/plans/{$version->plan_id}/retire")->assertOk();

    expect(blCall($owner, 'GET', '/api/plans')->json('body.data'))->toBe([])
        ->and($account->subscription->fresh()->plan_version_id)->toBe($version->id);
});

it('manages top-up packs and exchange rates', function () {
    pcatAdmin($this)->postJson('/api/superadmin/topup-packs', ['name' => '500 credits', 'credits' => 500, 'price_minor' => 60_000, 'currency' => 'EGP'])
        ->assertCreated()->assertJsonPath('body.validity_months', 12);

    pcatAdmin($this)->postJson('/api/superadmin/exchange-rates', ['currency' => 'EGP', 'usd_per_unit' => '0.0204', 'effective_from' => '2026-12-01'])
        ->assertCreated();
    pcatAdmin($this)->postJson('/api/superadmin/exchange-rates', ['currency' => 'EGP', 'usd_per_unit' => '0.03', 'effective_from' => '2026-12-01'])
        ->assertStatus(422);

    expect(Plan::count())->toBe(0);
});

it('keeps the catalogue to super admins (FR-008)', function () {
    [$owner] = blAccount();

    blCall($owner, 'GET', '/api/superadmin/plans')->assertForbidden();
});
