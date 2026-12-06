<?php

use App\Enums\OrderKind;
use App\Enums\SubscriptionState;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Notifications\BillingStandingNotification;
use App\Services\Billing\Orders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, US3: paying or voiding the last overdue order lifts grace or
| billing suspension in the same request; the manual suspension never moves.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

it('restores a grace account when its overdue order is paid by hand (US3-1)', function () {
    [$owner, $account] = pyActive();
    $order = pyGrace($account);

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$order->id}/mark-paid", ['reference' => 'bank-1'])->assertOk();

    $subscription = $account->subscription()->first();

    expect($subscription->state)->toBe(SubscriptionState::ACTIVE)
        ->and($subscription->grace_ends_at)->toBeNull()
        ->and($subscription->billing_notices_sent)->toBeNull();
    Notification::assertSentToTimes($owner, BillingStandingNotification::class, 2); // grace started, restored
    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.billing_restored']);
});

it('restores a billing-suspended account when the gateway reports payment', function () {
    pyFake();
    [$owner, $account, [$hotel]] = pyActive();
    $order = pySuspend($account);

    $attempt = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated()->json('body.attempt_id');
    pyPaidEvent($order, PaymentAttempt::findOrFail($attempt))->assertOk();

    expect($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);
    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $hotel->id])->assertCreated();
});

it('waits for every overdue order (US3-2)', function () {
    config(['billing.grace_days' => 14]);
    [, $account, [$hotel]] = pyActive();
    $renewal = pyRenew($account);
    $added = app(Orders::class)->forHotelAdded($account->subscription()->first(), $hotel, now());
    $this->travelTo($added->due_at->copy()->addMinute());
    pyEnforce();

    blPay($renewal, 'bank-1');
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::GRACE);

    blPay($added, 'bank-2');
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);
});

it('lifts when the overdue order is voided (US3-4)', function () {
    [, $account] = pyActive();
    $order = pySuspend($account);

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/accounts/{$account->id}/orders/adjustments", ['voids_order_id' => $order->id, 'reason' => 'waived'])->assertCreated();

    expect($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);
});

it('keeps billing and manual suspension apart, both ways (US3-3, SC-005)', function () {
    [$owner, $account, [$hotel]] = pyActive();
    $order = pySuspend($account);

    spSuspend($account);
    blPay($order, 'bank-1');

    expect($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE)
        ->and($account->fresh()->suspended_at)->not->toBeNull();
    $this->withHeaders(apiHeaders())->postJson('/api/login', ['email' => $owner->email, 'password' => 'password'])->assertForbidden();

    // The other way: lifting the manual suspension leaves a billing suspension.
    [$other, $otherAccount, [$otherHotel]] = pyActive();
    pySuspend($otherAccount);
    spSuspend($otherAccount);
    spReactivate($otherAccount);

    expect($otherAccount->subscription()->first()->state)->toBe(SubscriptionState::BILLING_SUSPENDED);
    $this->withHeaders(apiHeaders())->postJson('/api/login', ['email' => $other->email, 'password' => 'password'])->assertOk();
    blCall($other, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $otherHotel->id])
        ->assertStatus(402)
        ->assertJsonPath('body.reason', 'billing_suspended');
});

it('restarts the period from the payment when the suspension outlasted it (US3-5, FR-019)', function () {
    [, $account] = pyActive();
    $order = pySuspend($account);
    $this->travelTo($account->subscription()->first()->currentPeriod->ends_at->copy()->addDays(3));

    blPay($order, 'bank-1');

    $subscription = $account->subscription()->first()->fresh('currentPeriod');
    $restart = Order::query()->where('subscription_id', $subscription->id)->where('kind', OrderKind::PERIOD)->latest('created_at')->first();

    expect($subscription->state)->toBe(SubscriptionState::ACTIVE)
        ->and($subscription->period_anchor_at->equalTo(now()))->toBeTrue()
        ->and($subscription->currentPeriod->starts_at->equalTo(now()))->toBeTrue()
        ->and($restart->id)->not->toBe($order->id)
        ->and($restart->due_at)->not->toBeNull();
});

it('keeps the running period when paid before it ends', function () {
    [, $account] = pyActive();
    $order = pySuspend($account);
    $period = $account->subscription()->first()->current_period_id;

    blPay($order, 'bank-1');

    expect($account->subscription()->first()->current_period_id)->toBe($period);
});
