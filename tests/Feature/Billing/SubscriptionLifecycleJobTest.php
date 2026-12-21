<?php

use App\Enums\BillingNoticeKind;
use App\Enums\NotificationKind;
use App\Enums\OrderKind;
use App\Enums\SubscriptionState;
use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\Order;
use App\Models\Room;
use App\Models\User;
use App\Notifications\TrialEndingNotification;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 034: the lifecycle job. Trial reminders (US3-6), renewal and its orders
| (US5), catch-up after missed runs, and running twice changing nothing.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function ljRun(): void
{
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
}

it('reminds the owner at 3 days, 1 day and at the end, once each (US3-6)', function () {
    [$owner] = blAccount();

    $this->travelTo(now()->addDays(11)->addHour());
    ljRun();
    ljRun();
    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 1);

    $this->travelTo(now()->addDays(2));
    ljRun();
    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 2);

    $this->travelTo(now()->addDays(2));
    ljRun();
    ljRun();
    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 3);
    Notification::assertSentTo($owner, TrialEndingNotification::class, fn ($n) => $n->daysLeft === 0);
});

it('sends only the closest reminder when the job first runs late', function () {
    [$owner] = blAccount();

    $this->travelTo(now()->addDays(13)->addHours(6));
    ljRun();

    Notification::assertSentToTimes($owner, TrialEndingNotification::class, 1);
    Notification::assertSentTo($owner, TrialEndingNotification::class, fn ($n) => $n->daysLeft === 1);
});

it('renews from the old period end with a new order (US5-1, US5-6)', function () {
    [, $account] = blAccount([12]);
    $subscription = blActivate($account, blPlan('starter'));
    $firstEnd = $subscription->currentPeriod->ends_at;

    $this->travelTo($firstEnd->copy()->addMinute());
    ljRun();

    $subscription->refresh();
    expect($subscription->currentPeriod->starts_at->equalTo($firstEnd))->toBeTrue()
        ->and($subscription->periods()->count())->toBe(2);

    $order = $subscription->currentPeriod->order()->with('lines')->first();
    expect($order->kind)->toBe(OrderKind::PERIOD)
        ->and($order->lines)->toHaveCount(1)
        ->and($order->lines[0]->only(['plan_name', 'plan_version', 'from_plan_name', 'fee_minor', 'net_minor']))
        ->toBe(['plan_name' => 'Starter', 'plan_version' => 1, 'from_plan_name' => null, 'fee_minor' => 100_000, 'net_minor' => 100_000])
        ->and($order->vat_minor)->toBe(14_000)
        ->and($order->total_minor)->toBe(114_000);
});

it('renews an account of three hotels with one line at the plan\'s price (Q10)', function () {
    [, $account] = blAccount([12, 45, 3]);
    $subscription = blActivate($account, blPlan('starter', 100_000));

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    ljRun();

    $order = $subscription->fresh()->currentPeriod->order()->with('lines')->first();
    expect($order->lines)->toHaveCount(1)
        ->and($order->lines[0]->only(['plan_name', 'fee_minor', 'net_minor']))->toBe(['plan_name' => 'Starter', 'fee_minor' => 100_000, 'net_minor' => 100_000])
        ->and($order->net_minor)->toBe(100_000);
});

it('makes no order for a hotel added mid-period, and refunds none removed (spec 045, Q9)', function () {
    [, $account, [$hotel]] = blAccount([12]);
    $subscription = blActivate($account, blPlan('starter'));
    $period = $subscription->currentPeriod;
    $this->travelTo($period->starts_at->copy()->addSeconds(intdiv($period->starts_at->diffInSeconds($period->ends_at), 2)));

    $this->withHeaders(apiHeaders())
        ->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum')
        ->postJson("/api/superadmin/accounts/{$account->id}/hotels", ['name' => 'Second', 'slug' => 'second-'.uniqid(), 'city' => 'Luxor'])
        ->assertCreated();

    expect(Order::where('kind', OrderKind::HOTEL_ADDED)->count())->toBe(0)
        ->and(Order::where('subscription_id', $subscription->id)->count())->toBe(1);

    $hotel->delete();

    expect(Order::where('kind', OrderKind::ADJUSTMENT)->count())->toBe(0);
});

it('creates each missed period once, in order, and nothing on a second run (SC-006)', function () {
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));

    $this->travelTo($subscription->period_anchor_at->copy()->addMonthsNoOverflow(3)->addMinute());
    ljRun();
    ljRun();

    $periods = $subscription->fresh()->periods()->get();
    expect($periods)->toHaveCount(4)
        ->and(Order::where('kind', OrderKind::PERIOD)->count())->toBe(3);

    foreach ($periods->slice(1)->values() as $i => $period) {
        expect($period->starts_at->equalTo($periods[$i]->ends_at))->toBeTrue();
    }
});

it('leaves trials, cancelled and expired subscriptions out of renewal', function () {
    [, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));
    app(Subscriptions::class)->cancel($subscription);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    ljRun();

    expect($subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED)
        ->and($subscription->fresh()->periods()->count())->toBe(1);
});

it('keeps billing the room seat recount out of the request scope', function () {
    [, $account, [$hotel]] = blAccount([2]);

    expect(Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->count())->toBe(2)
        ->and($account->subscription->state)->toBe(SubscriptionState::TRIAL);
});

it('puts trial reminders in the inbox as well as the mailbox (spec 037, E6)', function () {
    [$owner] = blAccount();

    $notice = new TrialEndingNotification(3);
    $stored = $notice->toArray($owner);

    expect($notice->via($owner))->toBe(['database', 'mail'])
        ->and($notice->databaseType($owner))->toBe('billing.trial_ending')
        ->and($stored['hotel_id'])->toBeNull()
        ->and($stored['title'])->toBe('Your trial ends in 3 days')
        ->and((new TrialEndingNotification(0))->toArray($owner)['title'])->toBe('Your trial has ended');
});

it('keeps the billing notices\' stored types and maps each to its kind (spec 037)', function () {
    foreach (BillingNoticeKind::cases() as $kind) {
        expect(NotificationKind::fromStoredType("billing.{$kind->value}"))->toBe(NotificationKind::BILLING_STANDING);
    }

    expect(NotificationKind::fromStoredType('billing.payment_received'))->toBe(NotificationKind::BILLING_PAYMENT)
        ->and(NotificationKind::fromStoredType('credits.threshold'))->toBe(NotificationKind::CREDITS_THRESHOLD)
        ->and(NotificationKind::fromStoredType('unknown'))->toBeNull();
});
