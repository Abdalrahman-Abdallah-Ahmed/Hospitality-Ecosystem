<?php

use App\Enums\AiTriggerKind;
use App\Enums\PlanStatus;
use App\Enums\SubscriptionState;
use App\Exceptions\SubscriptionInactiveException;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\Order;
use App\Models\TopupPack;
use App\Notifications\BillingStandingNotification;
use App\Services\Billing\Orders;
use App\Services\Billing\Subscriptions;
use App\Support\Ai\AiCostContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, US2 (second half): grace ends unpaid and the account becomes
| read-only for billing; after the suspension length the subscription ends.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

it('has no grace by default: read-only as soon as an order falls overdue, not before', function () {
    [$owner, $account, [$hotel]] = pyActive();
    $renewal = pyRenew($account);

    $this->travelTo($renewal->due_at->copy()->subMinute());
    pyEnforce();
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);
    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $hotel->id])->assertCreated();

    $this->travelTo($renewal->due_at->copy()->addMinute());
    pyEnforce();

    $subscription = $account->subscription()->first();
    expect($subscription->state)->toBe(SubscriptionState::BILLING_SUSPENDED)
        ->and($subscription->grace_started_at)->toBeNull()
        ->and($subscription->grace_ends_at)->toBeNull();
    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.billing_suspended']);
    $this->assertDatabaseMissing('event_log', ['event_type' => 'billing.grace_started']);
    Notification::assertSentTo($owner, BillingStandingNotification::class, fn ($n) => $n->kind->value === 'suspended');
    Notification::assertNotSentTo($owner, BillingStandingNotification::class, fn ($n) => $n->kind->value === 'grace_started');

    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Spa', 'hotel_id' => $hotel->id])
        ->assertStatus(402)
        ->assertJsonPath('body.reason', 'billing_suspended');

    blPay($renewal->fresh(), 'bank-1');
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);
});

it('suspends at once when a cancelled account with an overdue order is resumed, with no grace', function () {
    [$owner, $account] = pyActive();
    $renewal = pyRenew($account);
    blCall($owner, 'POST', '/api/subscription/cancel')->assertOk();
    $this->travelTo($renewal->due_at->copy()->addMinute());
    pyEnforce();

    blCall($owner, 'POST', '/api/subscription/resume')->assertOk();

    expect($account->subscription()->first()->state)->toBe(SubscriptionState::BILLING_SUSPENDED);
});

it('suspends at grace end, read-only with its own reason, and leaves the manual suspension alone (US2-5, US2-6)', function () {
    config(['billing.grace_days' => 14]);
    [$owner, $account, [$hotel]] = pyActive();
    pySuspend($account);

    $subscription = $account->subscription()->first();

    expect($subscription->billing_suspension_ends_at->equalTo($subscription->billing_suspended_at->copy()->addDays(60)))->toBeTrue()
        ->and($account->fresh()->suspended_at)->toBeNull()
        ->and($account->fresh()->suspended_reason)->toBeNull();
    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.billing_suspended']);
    Notification::assertSentTo($owner, BillingStandingNotification::class, fn ($n) => $n->kind->value === 'suspended');

    // Login still works: a billing suspension is not a manual one.
    $this->withHeaders(apiHeaders())->postJson('/api/login', ['email' => $owner->email, 'password' => 'password'])->assertOk();

    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Tours', 'hotel_id' => $hotel->id])
        ->assertStatus(402)
        ->assertJsonPath('body.reason', 'billing_suspended')
        ->assertJsonPath('body.state', 'billing_suspended');
    blCall($owner, 'GET', '/api/activity-category')->assertOk();
    blCall($owner, 'GET', '/api/subscription')->assertOk()->assertJsonPath('body.state', 'billing_suspended');

    try {
        AiCostContext::for(AiTriggerKind::STAFF_REQUEST, $hotel, callback: fn () => null);
        $this->fail('AI ran for a billing-suspended account.');
    } catch (SubscriptionInactiveException $e) {
        expect($e->reason())->toBe('billing_suspended');
    }
});

it('pauses renewal while billing-suspended', function () {
    [, $account] = pyActive();
    pySuspend($account);
    $periods = Order::query()->where('hotel_group_id', $account->id)->count();

    $this->travelTo(now()->addMonths(2));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    expect(Order::query()->where('hotel_group_id', $account->id)->count())->toBe($periods)
        ->and($account->subscription()->first()->state)->toBe(SubscriptionState::BILLING_SUSPENDED);
});

it('expires after the suspension length, and the plan waits for the overdue orders (FR-019a)', function () {
    [$owner, $account] = pyActive();
    $overdue = pySuspend($account);
    $endsAt = $account->subscription()->first()->billing_suspension_ends_at;

    $this->travelTo($endsAt->copy()->subDays(7)->addMinute());
    pyEnforce();
    pyEnforce();
    Notification::assertSentTo($owner, BillingStandingNotification::class, fn ($n) => $n->kind->value === 'expiry_reminder');

    $this->travelTo($endsAt->copy()->addMinute());
    pyEnforce();

    $subscription = $account->subscription()->first();

    expect($subscription->state)->toBe(SubscriptionState::EXPIRED)
        ->and($subscription->billing_suspended_at)->toBeNull();
    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.billing_expired']);
    Notification::assertSentTo($owner, BillingStandingNotification::class, fn ($n) => $n->kind->value === 'expired');

    $plan = blPlan('next-'.uniqid());
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $plan->plan_id])
        ->assertStatus(409)
        ->assertJsonPath('body.reason', 'overdue_orders')
        ->assertJsonPath('body.overdue.0.total_minor', $overdue->total_minor);

    // Paying it now records the payment and changes no state.
    blPay($overdue, 'late-bank');
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::EXPIRED);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $plan->plan_id])->assertCreated();
});

it('lets voiding the overdue orders unblock the plan choice of an expired account', function () {
    [$owner, $account] = pyActive();
    $overdue = pySuspend($account);
    $this->travelTo($account->subscription()->first()->billing_suspension_ends_at->copy()->addMinute());
    pyEnforce();

    app(Orders::class)->void($overdue, 'written off', knSuperAdmin());

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('again-'.uniqid())->plan_id])->assertCreated();
});

it('refuses a top-up while billing-suspended', function () {
    [$owner, $account] = pyActive();
    pySuspend($account);
    $pack = TopupPack::create(['name' => '500 credits', 'credits' => 500, 'price_minor' => 25_000, 'currency' => 'EGP', 'validity_months' => 12, 'status' => PlanStatus::PUBLISHED]);

    blCall($owner, 'POST', '/api/subscription/topups', ['topup_pack_id' => $pack->id])->assertStatus(402);
});
