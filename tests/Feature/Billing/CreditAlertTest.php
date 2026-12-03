<?php

use App\Enums\CreditGrantSource;
use App\Enums\MeterFeature;
use App\Enums\UserRole;
use App\Jobs\Billing\ExpireCreditGrantsJob;
use App\Models\User;
use App\Notifications\CreditThresholdNotification;
use App\Services\Billing\CreditLedger;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 035, US5 / FR-024: the owner and every admin are told once at 80 %
| used and once at 0, by mail and in-app.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    config(['billing.trial_credit_allowance' => 100]);
    crRates(['ai_messages' => 1]);
    Notification::fake();
});

function caSent(int $threshold): int
{
    return User::all()->sum(fn (User $user) => Notification::sent($user, CreditThresholdNotification::class)
        ->filter(fn ($n) => $n->threshold === $threshold)->count());
}

it('tells the owner and each admin once at 80 % and once at 0 (US5 independent test)', function () {
    [$owner, , [$a, $b]] = blAccount([10, 10]);
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $b->id]);
    $employee = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $a->id]);
    [$stranger] = blAccount();

    crMeter($a, MeterFeature::AI_MESSAGES, 79);
    expect(caSent(80))->toBe(0);

    crMeter($a, MeterFeature::AI_MESSAGES, 1);
    Notification::assertSentTo([$owner, $admin], CreditThresholdNotification::class, fn ($n, $channels) => $n->threshold === 80 && $channels === ['mail', 'database']);
    Notification::assertNotSentTo([$employee, $stranger], CreditThresholdNotification::class);

    crMeter($a, MeterFeature::AI_MESSAGES, 20);
    crMeter($a, MeterFeature::AI_MESSAGES, 5);

    expect(caSent(80))->toBe(2)->and(caSent(100))->toBe(2);
});

it('re-arms a threshold when a grant lifts the account back above it', function () {
    [, $account, [$hotel]] = blAccount();

    crMeter($hotel, MeterFeature::AI_MESSAGES, 100);
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 50, now()->addYear(), 'topup:rearm');
    crMeter($hotel, MeterFeature::AI_MESSAGES, 50);

    expect(caSent(100))->toBe(2);
});

it('re-arms both thresholds in a new period', function () {
    [, $account, [$hotel]] = blAccount();
    $subscription = blActivate($account, blPlan('starter', credits: 100));
    crMeter($hotel, MeterFeature::AI_MESSAGES, 100);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    app(Subscriptions::class)->renew($subscription->fresh(), now());
    crMeter($hotel, MeterFeature::AI_MESSAGES, 100);

    expect(caSent(80))->toBe(2)->and(caSent(100))->toBe(2);
});

it('tells admins when an expiry brings the balance to 0', function () {
    [, $account] = blAccount();
    crDrain($account);
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 10, now()->addDay(), 'topup:short');
    Notification::fake();

    $this->travelTo(now()->addDays(2));
    app()->call([new ExpireCreditGrantsJob, 'handle']);

    expect(caSent(100))->toBe(1);
});

it('sends no 80 % notice in a period with nothing available', function () {
    config(['billing.trial_credit_allowance' => 0]);
    [, , [$hotel]] = blAccount();

    crMeter($hotel, MeterFeature::AI_MESSAGES, 1);

    expect(caSent(80))->toBe(0)->and(caSent(100))->toBe(1);
});

it('tells admins at 0 even before the expiry job has stamped a grant past its expiry', function () {
    [, $account, [$hotel]] = blAccount();
    crDrain($account);
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 50, now()->addDay(), 'topup:stale');
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 1, now()->addYear(), 'topup:one');
    Notification::fake();

    $this->travelTo(now()->addDays(2));   // the 50 are past expiry, not yet stamped
    crMeter($hotel, MeterFeature::AI_MESSAGES);

    expect(caSent(100))->toBe(1);
    Notification::assertSentTo(User::where('group_role', '!=', null)->first(), CreditThresholdNotification::class, fn ($n) => $n->queue === 'default');
});
