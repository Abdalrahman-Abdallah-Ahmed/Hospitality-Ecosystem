<?php

use App\Enums\OrderKind;
use App\Enums\PlanStatus;
use App\Enums\SubscriptionState;
use App\Models\Order;
use App\Models\TopupPack;
use App\Notifications\BillingStandingNotification;
use App\Services\Billing\Orders;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, US2 (first half): an overdue platform order puts an active account
| in grace, with reminders before it ends; grace keeps full service. Grace is
| off by default (BillingSuspensionTest covers that), so it is on here.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'billing.grace_days' => 14]);
    Notification::fake();
});

function bsPack(): TopupPack
{
    return TopupPack::create(['name' => '500 credits', 'credits' => 500, 'price_minor' => 25_000, 'currency' => 'EGP', 'validity_months' => 12, 'status' => PlanStatus::PUBLISHED]);
}

it('gives platform orders of a paying account a due date, and no other order (FR-016a)', function () {
    [$owner, $account, [$hotel]] = pyActive();
    $renewal = pyRenew($account);

    expect($renewal->due_at->equalTo($renewal->created_at->copy()->addDays(7)))->toBeTrue();

    $subscription = $account->subscription()->first();
    $added = app(Orders::class)->forHotelAdded($subscription, $hotel, now());
    $topup = app(Orders::class)->forTopup($subscription, bsPack(), $owner);
    $adjustment = app(Orders::class)->adjust($subscription, 5000, 'extra', knSuperAdmin());

    expect($added->due_at)->not->toBeNull()
        ->and($topup->due_at)->toBeNull()
        ->and($adjustment->due_at)->toBeNull()
        ->and(Order::query()->where('kind', OrderKind::FIRST_PERIOD)->sole()->due_at)->toBeNull();
});

it('gives no due date to the first order of a trial, which never enters grace', function () {
    [$owner, $account] = blAccount();
    $order = app(Subscriptions::class)->choose($account->subscription, blPlan('starter'), $owner)->pendingOrder;

    $this->travelTo(now()->addDays(10));
    pyEnforce();

    expect($order->due_at)->toBeNull()
        ->and($account->subscription->fresh()->state)->toBe(SubscriptionState::TRIAL);
});

it('starts grace once a renewal is overdue, and tells the owner and admins once (US2-1)', function () {
    [$owner, $account] = pyActive();
    $renewal = pyRenew($account);

    $this->travelTo($renewal->due_at->copy()->subMinute());
    pyEnforce();
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);

    $this->travelTo($renewal->due_at->copy()->addMinute());
    pyEnforce();
    pyEnforce();

    $subscription = $account->subscription()->first();

    expect($subscription->state)->toBe(SubscriptionState::GRACE)
        ->and($subscription->grace_ends_at->equalTo($renewal->due_at->copy()->addDays(14)))->toBeTrue();
    Notification::assertSentToTimes($owner, BillingStandingNotification::class, 1);
    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.grace_started']);

    blCall($owner, 'GET', '/api/subscription')
        ->assertJsonPath('body.state', 'grace')
        ->assertJsonPath('body.billing.overdue.0.total_minor', $renewal->total_minor)
        ->assertJsonPath('body.billing.grace_ends_at', $subscription->grace_ends_at->toIso8601String());
    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $owner->hotel_id])->assertCreated();
});

it('does not move grace for a second overdue order', function () {
    [, $account, [$hotel]] = pyActive();
    $renewal = pyGrace($account);
    $endsAt = $account->subscription()->first()->grace_ends_at;

    $added = app(Orders::class)->forHotelAdded($account->subscription()->first(), $hotel, now());
    $this->travelTo($added->due_at->copy()->addMinute());
    pyEnforce();

    expect($account->subscription()->first()->grace_ends_at->equalTo($endsAt))->toBeTrue();
});

it('reminds 7 and 1 days before grace ends, each once, and only the closest when late (US2-4)', function () {
    [$owner, $account] = pyActive();
    $renewal = pyGrace($account);
    $endsAt = $account->subscription()->first()->grace_ends_at;

    $this->travelTo($endsAt->copy()->subDays(7)->addMinute());
    pyEnforce();
    pyEnforce();
    $this->travelTo($endsAt->copy()->subHours(20));
    pyEnforce();
    pyEnforce();

    Notification::assertSentToTimes($owner, BillingStandingNotification::class, 3);
    expect($account->subscription()->first()->billing_notices_sent)->toEqualCanonicalizing(['grace_7d', 'grace_1d']);

    // Another account first seen 20 hours before the end gets the 1-day reminder only.
    [$late, $lateAccount] = pyActive();
    $lateRenewal = pyGrace($lateAccount);
    $this->travelTo($lateAccount->subscription()->first()->grace_ends_at->copy()->subHours(20));
    pyEnforce();

    Notification::assertSentToTimes($late, BillingStandingNotification::class, 2);
});

it('keeps a cancelled subscription cancelled with its overdue order', function () {
    [$owner, $account, [$hotel]] = pyActive();
    app(Subscriptions::class)->cancel($account->subscription()->first());
    $added = app(Orders::class)->forHotelAdded($account->subscription()->first(), $hotel, now());

    $this->travelTo($added->due_at->copy()->addMinute());
    pyEnforce();

    expect($account->subscription()->first()->state)->toBe(SubscriptionState::CANCELLED);
    blCall($owner, 'GET', '/api/subscription/orders?filter[overdue]=1')->assertOk()->assertJsonCount(1, 'body.data')->assertJsonPath('body.data.0.id', $added->id);
});

it('keeps renewing in grace', function () {
    [, $account] = pyActive();
    $renewal = pyGrace($account);

    pyRenew($account);

    expect(Order::query()->where('subscription_id', $account->subscription()->first()->id)->where('kind', OrderKind::PERIOD)->count())->toBe(2);
});

it('gives a resumed account its full grace for an order that fell overdue while cancelled', function () {
    [$owner, $account, [$hotel]] = pyActive();
    app(Subscriptions::class)->cancel($account->subscription()->first());
    $added = app(Orders::class)->forHotelAdded($account->subscription()->first(), $hotel, now());
    $this->travelTo($added->due_at->copy()->addDays(20));
    pyEnforce();
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::CANCELLED);

    app(Subscriptions::class)->resume($account->subscription()->first());
    pyEnforce();

    $subscription = $account->subscription()->first();

    expect($subscription->state)->toBe(SubscriptionState::GRACE)
        ->and($subscription->grace_ends_at->equalTo(now()->addDays(14)))->toBeTrue();
});

it('refuses to cancel in grace until the overdue orders are paid', function () {
    [$owner, $account] = pyActive();
    $renewal = pyGrace($account);

    blCall($owner, 'POST', '/api/subscription/cancel')
        ->assertStatus(409)
        ->assertJsonPath('body.reason', 'overdue_orders')
        ->assertJsonPath('body.overdue.0.total_minor', $renewal->total_minor);
});
