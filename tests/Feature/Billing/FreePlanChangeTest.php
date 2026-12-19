<?php

use App\Enums\PlanStatus;
use App\Enums\SubscriptionState;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\CreditGrant;
use App\Models\EventLog;
use App\Models\HotelGroup;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\TopupPack;
use App\Services\Billing\Subscriptions;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 044, User Story 3: Free → paid is a first payment (FR-016); paid →
| Free waits for the end of the paid period (FR-017); top-ups on Free (FR-018).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function fpchRun(): void
{
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
}

function fpchToFree(HotelGroup $account): Subscription
{
    return app(Subscriptions::class)->moveToFree($account->subscription()->firstOrFail(), 'trial_ended');
}

function fpchCause(): ?string
{
    return TenantContext::withoutScope(fn () => EventLog::query()->where('event_type', 'billing.moved_to_free')->latest('id')->first()?->context['cause'] ?? null);
}

it('upgrades from Free on payment, ending what is left of the Free credits (FR-016)', function () {
    blFreePlan(credits: 100);
    $pro = blPlan('pro', credits: 3000);
    [$owner, $account] = blAccount();
    $free = fpchToFree($account);
    $freeGrant = CreditGrant::query()->where('idempotency_key', 'period:'.$free->current_period_id)->firstOrFail();

    $this->travelTo(now()->addDays(3));
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $pro->plan_id])->assertCreated();
    expect($free->fresh()->state)->toBe(SubscriptionState::FREE);

    blPay($free->fresh()->pendingOrder, 'pro-payment');

    $subscription = $free->fresh();
    expect($subscription->state)->toBe(SubscriptionState::ACTIVE)
        ->and($subscription->plan_version_id)->toBe($pro->id)
        ->and($freeGrant->fresh()->remaining)->toBe(0)
        ->and(CreditGrant::query()->where('idempotency_key', 'period:'.$subscription->current_period_id)->value('remaining'))->toBe(3000);

    $activated = TenantContext::withoutScope(fn () => EventLog::query()->where('event_type', 'billing.activated')->latest('id')->first());
    expect($activated->context['from'] ?? null)->toBe('free');
});

it('moves a paid plan to Free at the end of the paid period, as the owner\'s downgrade (FR-017)', function () {
    blFreePlan();
    $starter = blPlan('starter');
    [$owner, $account] = blAccount();
    $subscription = blActivate($account, $starter);
    $free = Plan::query()->freeFallback()->firstOrFail();

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $free->id])
        ->assertStatus(202)
        ->assertJsonPath('body.cancel_at_period_end', true);

    expect($subscription->fresh()->state)->toBe(SubscriptionState::CANCELLED);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    fpchRun();

    expect($subscription->fresh()->state)->toBe(SubscriptionState::FREE)
        ->and(fpchCause())->toBe('owner_downgrade');
});

it('records a plain cancellation that ends on Free as such', function () {
    blFreePlan();
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));
    app(Subscriptions::class)->cancel($subscription);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    fpchRun();

    expect($subscription->fresh()->state)->toBe(SubscriptionState::FREE)
        ->and(fpchCause())->toBe('cancellation_ended');
});

it('keeps the paid plan when the owner resumes after choosing Free', function () {
    blFreePlan();
    [$owner, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));
    $free = Plan::query()->freeFallback()->firstOrFail();

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $free->id])->assertStatus(202);
    blCall($owner, 'POST', '/api/subscription/resume')->assertOk();

    expect($subscription->fresh()->scheduled_plan_version_id)->toBeNull();

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    fpchRun();

    expect($subscription->fresh()->state)->toBe(SubscriptionState::ACTIVE);
});

it('refuses Free during the trial, on Free, and while orders are overdue', function () {
    $free = blFreePlan()->plan;
    [$owner, $account] = blAccount();

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $free->id])
        ->assertStatus(422)->assertJsonPath('body.reason', 'free_starts_after_trial');

    fpchToFree($account);
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $free->id])->assertStatus(422);

    [$owner2, $account2] = blAccount();
    $subscription = blActivate($account2, blPlan('starter'));
    $subscription->forceFill(['state' => SubscriptionState::GRACE])->save();
    Order::query()->where('subscription_id', $subscription->id)->update(['paid_at' => null, 'due_at' => now()->subDay()]);

    blCall($owner2, 'POST', '/api/subscription/plan', ['plan_id' => $free->id])
        ->assertStatus(409)->assertJsonPath('body.reason', 'overdue_orders');
});

it('lets a Free account buy a top-up (FR-018)', function () {
    blFreePlan();
    [$owner, $account] = blAccount();
    fpchToFree($account);
    $pack = TopupPack::create(['name' => '500 credits', 'credits' => 500, 'price_minor' => 25_000, 'currency' => 'EGP', 'validity_months' => 12, 'status' => PlanStatus::PUBLISHED]);

    blCall($owner, 'POST', '/api/subscription/topups', ['topup_pack_id' => $pack->id])->assertCreated();
});

it('makes a cancelled account that still owes an order read-only, not Free (FR-007)', function () {
    blFreePlan();
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));
    app(Subscriptions::class)->cancel($subscription);
    Order::query()->where('subscription_id', $subscription->id)->update(['paid_at' => null, 'due_at' => now()->addDay()]);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    fpchRun();

    expect($subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED);
});
