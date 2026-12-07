<?php

use App\Enums\GatewayEventStatus;
use App\Enums\GatewayEventType;
use App\Enums\PaymentAttemptStatus;
use App\Enums\SubscriptionState;
use App\Jobs\Billing\ProcessGatewayEventJob;
use App\Models\GatewayEvent;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Notifications\PlatformAlertNotification;
use App\Services\Billing\Gateway\Drivers\KashierGateway;
use App\Services\Billing\Orders;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/*
| Spec 038, US1, US3: Kashier's webhooks are verified by their signature,
| stored once per transaction and status, and pay an order once.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'ops.alert_email' => 'ops@example.test']);
    Notification::fake();
    ksKashier();
});

it('pays a trial account\'s first order once from a signed Kashier success (US1-2, SC-003)', function () {
    [$owner, $account] = blAccount();
    $subscription = app(Subscriptions::class)->choose($account->subscription, blPlan('starter-'.uniqid(), credits: 100), $owner);
    $order = $subscription->pendingOrder;
    $attempt = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id'));
    $body = ksEvent($attempt, $order);

    foreach (range(1, 3) as $ignored) {
        ksWebhook($body)->assertOk();
    }

    $payment = Payment::query()->sole();
    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::ACTIVE)
        ->and($payment->provider)->toBe('kashier')
        ->and($payment->reference)->toBe('TX-249893963')
        ->and($payment->payment_attempt_id)->toBe($attempt->id)
        ->and($attempt->fresh()->status)->toBe(PaymentAttemptStatus::SUCCEEDED)
        ->and(GatewayEvent::query()->sole()->provider_event_id)->toBe('pay:TX-249893963:SUCCESS');
});

it('keeps only the card brand and masked number of a Kashier event', function () {
    [, , $order, $attempt] = ksCheckout();
    ksWebhook(ksEvent($attempt, $order))->assertOk();

    expect(GatewayEvent::query()->sole()->payload['card'])->toBe(['cardBrand' => 'Visa', 'maskedCard' => '450875******1019']);
});

it('refuses a webhook whose signature is missing, wrong or stale, and logs it (US3-1)', function (Closure $tamper) {
    [, , $order, $attempt] = ksCheckout();
    Log::spy();
    [$body, $signature] = $tamper(ksEvent($attempt, $order));

    ksWebhook($body, $signature)->assertStatus(400);

    expect(GatewayEvent::query()->count())->toBe(0)
        ->and($order->fresh()->paid_at)->toBeNull();
    Log::shouldHaveReceived('warning')->with('Payment webhook refused: signature does not verify.', Mockery::type('array'))->once();
})->with([
    'missing' => [fn (array $body) => [$body, '']],
    'wrong' => [fn (array $body) => [$body, str_repeat('0', 64)]],
    'body edited after signing' => [function (array $body) {
        $signature = ksSign($body['data']);
        $body['data']['amount'] = '1.00';

        return [$body, $signature];
    }],
    'signed with the other mode\'s key (US4-3)' => [fn (array $body) => [$body, ksSign($body['data'], 'live-mode-key')]],
]);

it('refuses a webhook that does not sign its amount, currency, status and order (FR-012)', function (string $field) {
    [, , $order, $attempt] = ksCheckout();
    $body = ksEvent($attempt, $order);
    $body['data']['signatureKeys'] = array_values(array_diff($body['data']['signatureKeys'], [$field]));

    ksWebhook($body)->assertStatus(400);

    expect(GatewayEvent::query()->count())->toBe(0);
})->with(['amount', 'currency', 'status', 'merchantOrderId']);

it('accepts an upper-case signature', function () {
    [, , $order, $attempt] = ksCheckout();
    $body = ksEvent($attempt, $order);

    ksWebhook($body, strtoupper(ksSign($body['data'])))->assertOk();

    expect($order->fresh()->paid_at)->not->toBeNull();
});

it('fails the attempt on a Kashier failure or rejection, with the reason (US2-4)', function (string $event) {
    [, , $order, $attempt] = ksCheckout();

    ksWebhook(ksEvent($attempt, $order, 'webhook-pay-failure', event: $event))->assertOk();

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::FAILED)
        ->and($attempt->fresh()->failure_reason)->toBe('05 Do not honour')
        ->and($order->fresh()->paid_at)->toBeNull();
})->with(['pay', 'reject']);

it('leaves the attempt pending on a pending status (US3-5)', function () {
    [, , $order, $attempt] = ksCheckout();

    ksWebhook(ksEvent($attempt, $order, 'webhook-pay-pending'))->assertOk();

    expect(GatewayEvent::query()->sole()->status)->toBe(GatewayEventStatus::IGNORED)
        ->and($attempt->fresh()->status)->toBe(PaymentAttemptStatus::PENDING);
});

it('stores a wrong amount or currency as a mismatch and pays nothing (US3-4)', function (array $data) {
    [, , $order, $attempt] = ksCheckout();

    ksWebhook(ksEvent($attempt, $order, data: $data))->assertOk();

    expect(GatewayEvent::query()->sole()->status)->toBe(GatewayEventStatus::MISMATCH)
        ->and($order->fresh()->paid_at)->toBeNull();
    Notification::assertSentOnDemand(PlatformAlertNotification::class);
})->with([
    'one minor unit short' => [['amount' => '0.01']],
    'another currency' => [['currency' => 'GBP']],
    'more than two decimals' => [['amount' => '1.001']],
]);

it('records refunds, voids and reversals and changes nothing else (US3-6)', function (string $event) {
    [, $account, $order, $attempt] = ksCheckout();
    ksWebhook(ksEvent($attempt, $order))->assertOk();
    $state = $account->subscription()->first()->state;

    ksWebhook(ksEvent($attempt, $order, 'webhook-refund-success', ['transactionId' => "TX-{$event}"], event: $event))->assertOk();

    $refund = GatewayEvent::query()->where('provider_event_id', "{$event}:TX-{$event}:SUCCESS:".KashierGateway::toDecimal((int) $order->total_minor, $order->currency))->sole();
    expect($refund->type)->toBe(GatewayEventType::REFUNDED)
        ->and($refund->status)->toBe(GatewayEventStatus::PROCESSED)
        ->and($refund->payment_id)->toBe(Payment::query()->where('order_id', $order->id)->sole()->id)
        ->and($refund->payload['event'])->toBe($event)
        ->and($order->fresh()->paid_at)->not->toBeNull()
        ->and($account->subscription()->first()->state)->toBe($state);
    Notification::assertSentOnDemand(PlatformAlertNotification::class);
})->with(['refund', 'partial_refund', 'void', 'reversal']);

it('stores an event for an attempt the platform does not know as unmatched (US3-7)', function () {
    [, , $order, $attempt] = ksCheckout();

    ksWebhook(ksEvent($attempt, $order, data: ['merchantOrderId' => 'SOMEONE-ELSE-1']))->assertOk();

    expect(GatewayEvent::query()->sole()->status)->toBe(GatewayEventStatus::UNMATCHED)
        ->and($order->fresh()->paid_at)->toBeNull();
});

it('still pays the order when the success arrives after the attempt was abandoned', function () {
    [, , $order, $attempt] = ksCheckout();
    $attempt->update(['status' => PaymentAttemptStatus::ABANDONED, 'completed_at' => now()]);

    ksWebhook(ksEvent($attempt, $order))->assertOk();

    expect($order->fresh()->paid_at)->not->toBeNull()
        ->and($attempt->fresh()->status)->toBe(PaymentAttemptStatus::SUCCEEDED);
});

it('keeps a second payment of a paid or voided order as a duplicate for a refund', function (bool $void) {
    [, , $order, $attempt] = ksCheckout();
    $void ? app(Orders::class)->void($order, 'test', null) : blPay($order, 'bank-1');

    ksWebhook(ksEvent($attempt, $order))->assertOk();

    expect($attempt->fresh()->failure_reason)->toBe('duplicate_payment')
        ->and(Payment::query()->where('provider', 'kashier')->count())->toBe(0);
    Notification::assertSentOnDemand(PlatformAlertNotification::class);
})->with(['paid by hand' => false, 'voided' => true]);

it('refuses an event that names no transaction, so it cannot hide later ones (review)', function () {
    [, , $order, $attempt] = ksCheckout();
    $body = ksEvent($attempt, $order, data: ['transactionId' => '']);

    ksWebhook($body)->assertStatus(400);

    expect(GatewayEvent::query()->count())->toBe(0);
});

it('keeps two partial refunds of one payment apart (review)', function () {
    [, , $order, $attempt] = ksCheckout();
    ksWebhook(ksEvent($attempt, $order))->assertOk();

    ksWebhook(ksEvent($attempt, $order, 'webhook-refund-success', ['amount' => '1.00'], event: 'partial_refund'))->assertOk();
    ksWebhook(ksEvent($attempt, $order, 'webhook-refund-success', ['amount' => '2.00'], event: 'partial_refund'))->assertOk();

    expect(GatewayEvent::query()->where('type', GatewayEventType::REFUNDED)->count())->toBe(2);
});

it('reads a signed field that is not plain text without failing (review)', function () {
    [, , $order, $attempt] = ksCheckout();
    $body = ksEvent($attempt, $order, 'webhook-pay-failure', ['transactionResponseCode' => ['code' => '05']]);
    $body['data']['signatureKeys'] = array_values(array_diff($body['data']['signatureKeys'], ['transactionResponseCode']));

    ksWebhook($body)->assertOk();

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::FAILED);
});

it('keeps the page open after a declined try, until its tries run out (review)', function () {
    [$owner, , $order, $attempt] = ksCheckout();

    foreach (['TX-D1', 'TX-D2'] as $tx) {
        ksWebhook(ksEvent($attempt, $order, 'webhook-pay-failure', ['transactionId' => $tx]))->assertOk();
        blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertOk()->assertJsonPath('body.attempt_id', $attempt->id);
    }
    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")
        ->assertJsonPath('body.status', 'failed')
        ->assertJsonPath('body.checkout_url', $attempt->fresh()->checkout_url);

    ksWebhook(ksEvent($attempt, $order, 'webhook-pay-failure', ['transactionId' => 'TX-D3']))->assertOk();
    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated()->assertJsonPath('body.reused', false);

    // A success on the first page still pays the order.
    ksWebhook(ksEvent($attempt, $order))->assertOk();
    expect($order->fresh()->paid_at)->not->toBeNull();
});

it('applies a stored event again when it was left unapplied (review)', function () {
    [, , $order, $attempt] = ksCheckout();
    Bus::fake([ProcessGatewayEventJob::class]);
    $body = ksEvent($attempt, $order);

    ksWebhook($body)->assertOk();
    ksWebhook($body)->assertOk();
    Bus::assertDispatchedTimes(ProcessGatewayEventJob::class, 1);

    $this->travel(6)->minutes();
    ksWebhook($body)->assertOk();
    Bus::assertDispatchedTimes(ProcessGatewayEventJob::class, 2);
});

it('stores no card token, holder name, expiry or payer IP from a webhook', function () {
    [, , $order, $attempt] = ksCheckout();
    $body = ksEvent($attempt, $order, data: [
        'sourceOfFunds' => ['cardInfo' => ['cardBrand' => 'Visa', 'maskedCard' => '450875******1019', 'cardHolderName' => 'John Doe', 'cardDataToken' => 'tok-secret', 'ccvToken' => 'ccv-secret', 'expiryMonth' => '12', 'expiryYear' => '30']],
        'metaData' => ['termsAndConditions' => ['ip' => '203.0.113.7']],
    ]);

    ksWebhook($body)->assertOk();

    $payload = GatewayEvent::query()->sole()->payload;
    expect($payload['card'])->toBe(['cardBrand' => 'Visa', 'maskedCard' => '450875******1019'])
        ->and($payload)->not->toHaveKeys(['sourceOfFunds', 'metaData'])
        ->and(json_encode($payload))->not->toContain('tok-secret')
        ->not->toContain('ccv-secret')
        ->not->toContain('John Doe')
        ->not->toContain('203.0.113.7');
});
