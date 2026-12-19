<?php

use App\Enums\BillingNoticeKind;
use App\Enums\CreditGrantSource;
use App\Enums\SubscriptionState;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\CreditGrant;
use App\Models\EventLog;
use App\Models\Order;
use App\Notifications\BillingStandingNotification;
use App\Notifications\TrialEndingNotification;
use App\Services\Billing\Subscriptions;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 044, User Story 1: an unpaid trial moves to the Free plan instead of
| becoming read-only, with its monthly credits and no order (FR-005, FR-009,
| FR-019, FR-020, FR-021).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function fptRun(): void
{
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
}

/** @return list<EventLog> */
function fptEvents(string $type): array
{
    return TenantContext::withoutScope(fn () => EventLog::query()->where('event_type', $type)->get()->all());
}

it('moves an ended trial to Free with its credits and no order (US1-1, US1-3)', function () {
    $free = blFreePlan(credits: 100);
    [$owner, $account] = blAccount();
    $subscription = $account->subscription;

    $this->travelTo($subscription->trial_ends_at->copy()->addMinute());
    fptRun();

    $subscription->refresh();
    expect($subscription->state)->toBe(SubscriptionState::FREE)
        ->and($subscription->plan_version_id)->toBe($free->id)
        ->and($subscription->terms['ai_features'])->toBe(['concierge'])
        ->and($subscription->currentPeriod->order_id)->toBeNull()
        ->and($subscription->currentPeriod->included_credits)->toBe(100)
        ->and(Order::query()->where('hotel_group_id', $account->id)->count())->toBe(0);

    $grant = CreditGrant::query()->where('idempotency_key', 'period:'.$subscription->current_period_id)->firstOrFail();
    expect($grant->source)->toBe(CreditGrantSource::PLAN_PERIOD)
        ->and($grant->remaining)->toBe(100);

    $trial = CreditGrant::query()->where('idempotency_key', 'trial:'.$subscription->id)->firstOrFail();
    expect($trial->remaining)->toBe(0)->and($trial->expired_at)->not->toBeNull();

    $event = fptEvents('billing.moved_to_free')[0];
    expect($event->context)->toMatchArray(['cause' => 'trial_ended', 'plan_version_id' => $free->id]);

    Notification::assertSentTo($owner, BillingStandingNotification::class, fn ($n) => $n->kind === BillingNoticeKind::MOVED_TO_FREE);
    Notification::assertNotSentTo($owner, TrialEndingNotification::class, fn ($n) => $n->daysLeft === 0);
});

it('makes the trial read-only as before when no Free plan is published (FR-005)', function () {
    [$owner, $account] = blAccount();

    $this->travelTo($account->subscription->trial_ends_at->copy()->addMinute());
    fptRun();

    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED)
        ->and(fptEvents('billing.moved_to_free'))->toBe([]);
    Notification::assertSentTo($owner, TrialEndingNotification::class, fn ($n) => $n->daysLeft === 0);
    Notification::assertNotSentTo($owner, BillingStandingNotification::class);
});

it('keeps an unpaid plan choice payable, and paying it starts the plan', function () {
    blFreePlan();
    $starter = blPlan('starter');
    [, $account] = blAccount();
    $subscription = app(Subscriptions::class)->choose($account->subscription, $starter, null);

    $this->travelTo($subscription->trial_ends_at->copy()->addMinute());
    fptRun();

    $subscription->refresh();
    expect($subscription->state)->toBe(SubscriptionState::FREE)
        ->and($subscription->pending_plan_version_id)->toBe($starter->id);

    $this->travelTo(now()->addHour());
    blPay($subscription->pendingOrder, 'late-payment');

    expect($subscription->fresh()->state)->toBe(SubscriptionState::ACTIVE)
        ->and($subscription->fresh()->plan_version_id)->toBe($starter->id);
});

it('moves an extended trial only when the new end comes', function () {
    blFreePlan();
    [, $account] = blAccount();
    $subscription = app(Subscriptions::class)->extendTrial($account->subscription, now()->addDays(20), 'Sales call');

    $this->travelTo(now()->addDays(15));
    fptRun();
    expect($subscription->fresh()->state)->toBe(SubscriptionState::TRIAL);

    $this->travelTo(now()->addDays(6));
    fptRun();
    expect($subscription->fresh()->state)->toBe(SubscriptionState::FREE);
});

it('tells the owner before the end that the account moves to Free (FR-020)', function () {
    blFreePlan();
    [$owner, $account] = blAccount();

    $this->travelTo($account->subscription->trial_ends_at->copy()->subDays(3)->addHour());
    fptRun();

    Notification::assertSentTo($owner, TrialEndingNotification::class, fn ($n) => $n->daysLeft === 3 && str_contains($n->body(), 'Free'));
});

it('leaves a subscription alone when it is no longer what the move expected (review)', function () {
    blFreePlan();
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));
    $stale = $subscription->fresh();
    app(Subscriptions::class)->cancel($subscription);
    app(Subscriptions::class)->resume($subscription->fresh());

    $result = app(Subscriptions::class)->moveToFree($stale->forceFill(['state' => SubscriptionState::CANCELLED]), 'cancellation_ended');

    expect($result->state)->toBe(SubscriptionState::ACTIVE)
        ->and($subscription->fresh()->plan_version_id)->toBe($subscription->plan_version_id);
});

it('grants one Free period however often the move runs', function () {
    blFreePlan();
    [, $account] = blAccount();
    $subscription = $account->subscription;

    app(Subscriptions::class)->moveToFree($subscription, 'trial_ended');
    app(Subscriptions::class)->moveToFree($subscription, 'trial_ended');

    expect($subscription->fresh()->periods()->count())->toBe(1)
        ->and(CreditGrant::query()->where('hotel_group_id', $account->id)->where('source', CreditGrantSource::PLAN_PERIOD)->count())->toBe(1);
});

it('makes a trial over the Free plan\'s limits read-only instead (FR-015a)', function () {
    [, $account] = blAccount([45]);
    blFreePlan(maxRooms: 30);   // published after the trial started: no room limit on it

    $this->travelTo($account->subscription->trial_ends_at->copy()->addMinute());
    fptRun();

    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED);
});
