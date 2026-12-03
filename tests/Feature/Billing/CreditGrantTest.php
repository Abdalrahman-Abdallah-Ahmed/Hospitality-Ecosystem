<?php

use App\Enums\CreditEntryKind;
use App\Enums\CreditGrantSource;
use App\Events\Billing\SubscriptionUpgraded;
use App\Events\Billing\TrialStarted;
use App\Models\CreditBalance;
use App\Models\CreditEntry;
use App\Models\CreditGrant;
use App\Models\Order;
use App\Services\Billing\PlanChanges;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 035, US1: spec 034's credit figures become ledger grants.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('grants the trial allowance when a trial starts, valid until it ends (FR-005)', function () {
    [, $account] = blAccount();
    $subscription = $account->subscription;

    $grant = CreditGrant::query()->where('hotel_group_id', $account->id)->where('source', CreditGrantSource::TRIAL)->sole();

    expect($grant->credits)->toBe(200)
        ->and($grant->remaining)->toBe(200)
        ->and($grant->expires_at->equalTo($subscription->trial_ends_at))->toBeTrue()
        ->and(CreditBalance::find($account->id)->balance)->toBe(200)
        ->and(CreditEntry::query()->where('credit_grant_id', $grant->id)->sole()->kind)->toBe(CreditEntryKind::GRANT);
});

it('grants a period its included credits and expires the trial at activation, even early (FR-006)', function () {
    [, $account] = blAccount();
    $this->travelTo(now()->addDays(5));

    $subscription = blActivate($account, blPlan('starter', credits: 1500));
    $period = $subscription->currentPeriod;

    $trial = CreditGrant::query()->where('idempotency_key', 'trial:'.$subscription->id)->sole();
    $plan = CreditGrant::query()->where('idempotency_key', 'period:'.$period->id)->sole();

    expect($trial->remaining)->toBe(0)
        ->and($trial->expired_at->equalTo($period->starts_at))->toBeTrue()
        ->and($plan->source)->toBe(CreditGrantSource::PLAN_PERIOD)
        ->and($plan->credits)->toBe(1500)
        ->and($plan->expires_at->equalTo($period->ends_at))->toBeTrue()
        ->and(crAvailable($account))->toBe(1500);
});

it('grants each renewal its own period credits', function () {
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter', credits: 1000));

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    app(Subscriptions::class)->renew($subscription->fresh(), now());

    expect(CreditGrant::query()->where('hotel_group_id', $account->id)->where('source', CreditGrantSource::PLAN_PERIOD)->count())->toBe(2)
        ->and(crAvailable($account))->toBe(1000);
});

it('grants an upgrade the difference in included credits for 12 months (FR-007)', function () {
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter', [100_000, 200_000, 300_000], credits: 1000));

    app(PlanChanges::class)->change($subscription, blPlan('pro', [150_000, 250_000, 350_000], credits: 3000), null);

    $grant = CreditGrant::query()->where('hotel_group_id', $account->id)->where('source', CreditGrantSource::UPGRADE)->sole();

    expect($grant->credits)->toBe(2000)
        ->and($grant->expires_at->isSameDay(now()->addMonths(12)))->toBeTrue()
        ->and(crAvailable($account))->toBe(3000);
});

it('grants once however many times an event arrives (FR-004)', function () {
    [, $account] = blAccount();
    $subscription = $account->subscription;

    TrialStarted::dispatch($subscription);
    TrialStarted::dispatch($subscription);

    $upgraded = blActivate($account, blPlan('starter', [100_000, 200_000, 300_000], credits: 1000));
    app(PlanChanges::class)->change($upgraded, blPlan('pro', [150_000, 250_000, 350_000], credits: 3000), null);
    $upgrade = CreditGrant::query()->where('source', CreditGrantSource::UPGRADE)->sole();
    SubscriptionUpgraded::dispatch($upgraded->fresh(), Order::findOrFail($upgrade->origin_id), 2000, now()->addYear());

    expect(CreditGrant::query()->where('hotel_group_id', $account->id)->where('source', CreditGrantSource::TRIAL)->count())->toBe(1)
        ->and(CreditGrant::query()->where('source', CreditGrantSource::UPGRADE)->count())->toBe(1);
});
