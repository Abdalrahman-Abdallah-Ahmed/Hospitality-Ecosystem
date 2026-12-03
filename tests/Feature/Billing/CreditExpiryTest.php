<?php

use App\Enums\CreditEntryKind;
use App\Enums\CreditGrantSource;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Jobs\Billing\ExpireCreditGrantsJob;
use App\Models\CreditEntry;
use App\Models\CreditGrant;
use App\Services\Billing\CreditLedger;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 035, US3 / FR-016: unspent credits expire at their grant's expiry, once.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function ceRun(): void
{
    app()->call([new ExpireCreditGrantsJob, 'handle']);
}

it('expires exactly the unspent remainder, once', function () {
    [, $account] = blAccount();
    $grant = app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 40, now()->addDay(), 'topup:x');
    crDrain($account);
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 40, now()->addDay(), 'topup:y');

    $this->travelTo(now()->addDays(2));
    ceRun();
    ceRun();

    $expiry = CreditEntry::query()->where('kind', CreditEntryKind::EXPIRY)->where('credit_grant_id', CreditGrant::where('idempotency_key', 'topup:y')->value('id'))->sole();

    expect($expiry->credits)->toBe(-40)
        ->and(CreditEntry::query()->where('kind', CreditEntryKind::EXPIRY)->where('credit_grant_id', $grant->id)->count())->toBe(0)
        ->and(crAvailable($account))->toBe(0);
});

it('lets a renewal expire the old plan credits and keeps top-ups', function () {
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter', credits: 100));
    $topup = app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 30, now()->addYear(), 'topup:keep');

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    app(Subscriptions::class)->renew($subscription->fresh(), now());
    ceRun();

    $old = CreditGrant::query()->where('idempotency_key', 'period:'.$subscription->current_period_id)->sole();

    expect($old->expired_at)->not->toBeNull()
        ->and($topup->fresh()->remaining)->toBe(30)
        ->and(crAvailable($account))->toBe(130);
});

it('expires the trial credits of a trial that ends unconverted', function () {
    [, $account] = blAccount();

    $this->travelTo(now()->addDays((int) config('billing.trial_days') + 1));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    ceRun();

    expect(CreditGrant::query()->where('idempotency_key', 'trial:'.$account->subscription->id)->sole()->expired_at)->not->toBeNull()
        ->and(crAvailable($account))->toBe(0);
});

it('keeps expiring the other grants when one fails', function () {
    [, $account] = blAccount();
    $bad = app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 10, now()->addDay(), 'topup:bad');
    $good = app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 10, now()->addDay(), 'topup:good');

    // A stray expiry line makes the bad grant's own expiry hit the one-expiry-per-grant index.
    CreditEntry::create(['hotel_group_id' => $account->id, 'kind' => CreditEntryKind::EXPIRY, 'credits' => 0, 'credit_grant_id' => $bad->id, 'occurred_at' => now()]);

    $this->travelTo(now()->addDays(2));
    ceRun();

    expect($good->fresh()->expired_at)->not->toBeNull()
        ->and($bad->fresh()->expired_at)->toBeNull();
});
