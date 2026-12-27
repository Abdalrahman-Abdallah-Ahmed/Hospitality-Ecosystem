<?php

use App\Contracts\Billing\PaymentGateway;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethodKind;
use App\Enums\SubscriptionState;
use App\Exceptions\Billing\GatewayUnavailable;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Notifications\PaymentNotification;
use App\Services\Billing\Gateway\CheckoutSession;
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

it('gives back the open checkout instead of opening a second one (spec 038, FR-002a)', function () {
    [$owner, , $order] = coPendingTrial();

    $first = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated();
    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertOk()
        ->assertJsonPath('body.reused', true)
        ->assertJsonPath('body.attempt_id', $first->json('body.attempt_id'))
        ->assertJsonPath('body.checkout_url', $first->json('body.checkout_url'));

    expect(FakeGateway::$checkouts)->toBe(1)
        ->and(PaymentAttempt::query()->count())->toBe(1);
});

it('refuses a second page while one is still being opened for the order (review)', function () {
    [$owner, , $order] = coPendingTrial();
    PaymentAttempt::create([
        'hotel_group_id' => $order->hotel_group_id, 'order_id' => $order->id, 'provider' => 'fake',
        'trigger' => 'checkout', 'status' => 'pending',
    ]);

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertStatus(409)
        ->assertJsonPath('body.reason', 'checkout_starting');

    $this->travel(31)->seconds();
    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated();
});

it('opens a new checkout once the open one is about to close, and keeps the old one pending', function () {
    [$owner, , $order] = coPendingTrial();

    $first = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id');
    $this->travelTo(PaymentAttempt::findOrFail($first)->expires_at->copy()->subMinute());
    $second = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated()->assertJsonPath('body.reused', false)->json('body.attempt_id');

    expect($second)->not->toBe($first)
        ->and(PaymentAttempt::findOrFail($first)->status)->toBe(PaymentAttemptStatus::PENDING);
});

it('fails the attempt and answers provider unavailable when the provider cannot open a page', function () {
    [$owner, , $order] = coPendingTrial();
    app()->bind(PaymentGateway::class, fn () => new class extends FakeGateway
    {
        public function checkout(Order $order, PaymentAttempt $attempt, string $returnUrl, string $language): CheckoutSession
        {
            throw new GatewayUnavailable;
        }
    });

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertStatus(503)
        ->assertJsonPath('body.reason', 'payment_provider_unavailable');

    expect(PaymentAttempt::query()->sole()->status)->toBe(PaymentAttemptStatus::FAILED)
        ->and(PaymentAttempt::query()->sole()->failure_reason)->toBe('provider_unavailable');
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
