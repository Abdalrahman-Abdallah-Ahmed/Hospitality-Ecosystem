<?php

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethodKind;
use App\Enums\SubscriptionState;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Notifications\PaymentNotification;
use App\Services\Billing\Gateway\Drivers\FakeGateway;
use App\Services\Billing\Orders;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, US1: the owner pays an order on the provider's page; the provider's
| success event pays it once, and what spec 034/035 attach to it follows.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
    pyFake();
});

/** A trial account with a chosen, unpaid plan. */
function coPendingTrial(): array
{
    [$owner, $account] = blAccount();
    $subscription = app(Subscriptions::class)->choose($account->subscription, blPlan('starter-'.uniqid(), credits: 100), $owner);

    return [$owner, $account, $subscription->pendingOrder];
}

it('pays a pending first order by checkout and activates the account once (US1-1, US1-2, US1-3)', function () {
    [$owner, $account, $order] = coPendingTrial();

    $response = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertCreated()
        ->assertJsonPath('body.status', 'pending');

    expect($response->json('body.checkout_url'))->toStartWith('https://fake-gateway.test/checkout/')
        ->and($account->subscription->fresh()->state)->toBe(SubscriptionState::TRIAL);

    blCall($owner, 'GET', "/api/subscription/orders/{$order->id}")->assertJsonPath('body.payment_in_progress', true);

    $attempt = PaymentAttempt::findOrFail($response->json('body.attempt_id'));
    pyPaidEvent($order, $attempt)->assertOk();
    pyPaidEvent($order, $attempt)->assertOk();

    $subscription = $account->subscription->fresh();
    $payment = Payment::query()->sole();

    expect($subscription->state)->toBe(SubscriptionState::ACTIVE)
        ->and($attempt->fresh()->status)->toBe(PaymentAttemptStatus::SUCCEEDED)
        ->and($payment->method)->toBe(PaymentMethodKind::GATEWAY)
        ->and($payment->provider)->toBe('fake')
        ->and($payment->amount_minor)->toBe($order->total_minor)
        ->and(crAvailable($account))->toBe(100);

    blCall($owner, 'GET', "/api/subscription/orders/{$order->id}")
        ->assertJsonPath('body.payment.method', 'gateway')
        ->assertJsonPath('body.payment_in_progress', false);
    Notification::assertSentToTimes($owner, PaymentNotification::class, 1);
});

it('abandons an earlier checkout when the owner starts another', function () {
    [$owner, , $order] = coPendingTrial();

    $first = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id');
    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated();

    expect(PaymentAttempt::findOrFail($first)->status)->toBe(PaymentAttemptStatus::ABANDONED);
});

it('answers online_payment_unavailable while no provider is configured (US1-5)', function () {
    config(['billing.gateway.driver' => 'none']);
    [$owner, , $order] = coPendingTrial();

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'online_payment_unavailable');

    expect(PaymentAttempt::query()->count())->toBe(0);
    blCall($owner, 'GET', '/api/subscription')->assertJsonPath('body.online_payment_available', false);
});

it('refuses a currency the provider does not support', function () {
    FakeGateway::refuseCurrency('EGP');
    [$owner, , $order] = coPendingTrial();

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'currency_not_supported');
});

it('refuses paid and voided orders and hides other accounts orders', function () {
    [$owner, $account, $order] = coPendingTrial();
    [, , $other] = coPendingTrial();

    blCall($owner, 'POST', "/api/subscription/orders/{$other->id}/pay")->assertNotFound();

    app(Orders::class)->void($order, 'test', null);
    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertStatus(409)->assertJsonPath('body.reason', 'voided');

    blActivate($account, blPlan('second', credits: 10));
    $renewal = pyRenew($account);
    blPay($renewal, 'bank-1');
    blCall($owner, 'POST', "/api/subscription/orders/{$renewal->id}/pay")->assertStatus(409)->assertJsonPath('body.reason', 'already_paid');
});

it('lets an expired account pay its way back', function () {
    [$owner, $account, $order] = coPendingTrial();
    $this->travelTo(now()->addDays((int) config('billing.trial_days') + 1));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED);

    $attempt = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated()->json('body.attempt_id');
    pyPaidEvent($order, PaymentAttempt::findOrFail($attempt))->assertOk();

    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::ACTIVE);
});

it('tells the owner once for a payment recorded by hand, and not again on a repeat', function () {
    [$owner, , $order] = coPendingTrial();
    $superAdmin = knSuperAdmin();

    $this->withHeaders(apiHeaders())->actingAs($superAdmin, 'sanctum')
        ->postJson("/api/superadmin/orders/{$order->id}/mark-paid", ['reference' => 'bank-7'])->assertOk();
    $this->withHeaders(apiHeaders())->actingAs($superAdmin, 'sanctum')
        ->postJson("/api/superadmin/orders/{$order->id}/mark-paid", ['reference' => 'bank-7'])->assertOk();

    $payment = Payment::query()->sole();

    expect($payment->method)->toBe(PaymentMethodKind::OTHER)
        ->and($payment->recorded_by)->toBe($superAdmin->id);
    Notification::assertSentToTimes($owner, PaymentNotification::class, 1);
});
