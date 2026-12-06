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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, US6: provider events are verified, stored once, processed in the
| background, and never pay twice or undo a payment.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'ops.alert_email' => 'ops@example.test']);
    Notification::fake();
    pyFake();
});

function gwCheckout(): array
{
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    $attempt = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id'));

    return [$owner, $account, $order, $attempt];
}

it('stores and processes the same event once, however often it arrives (FR-013, SC-002)', function () {
    [, , $order, $attempt] = gwCheckout();

    foreach (range(1, 3) as $ignored) {
        pyPaidEvent($order, $attempt, ['id' => 'evt_same'])->assertOk()->assertJsonPath('body', null);
    }

    expect(GatewayEvent::query()->count())->toBe(1)
        ->and(Payment::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and(GatewayEvent::query()->sole()->status)->toBe(GatewayEventStatus::PROCESSED);
});

it('dispatches the job only for a new event', function () {
    [, , $order, $attempt] = gwCheckout();
    Bus::fake([ProcessGatewayEventJob::class]);

    pyPaidEvent($order, $attempt, ['id' => 'evt_once']);
    pyPaidEvent($order, $attempt, ['id' => 'evt_once']);

    Bus::assertDispatchedTimes(ProcessGatewayEventJob::class, 1);
});

it('applies each event type once when it is sent twice', function (GatewayEventType $type) {
    [, , $order, $attempt] = gwCheckout();
    blPay($order->fresh(), 'fake_pi_'.$order->id);

    $fields = ['order_id' => $order->id, 'attempt_id' => $attempt->id, 'amount_minor' => $order->total_minor, 'currency' => $order->currency, 'reference' => 'fake_pi_'.$order->id];

    pyWebhook($type, ['id' => "evt_{$type->value}", ...$fields])->assertOk();
    $state = [Payment::query()->count(), PaymentAttempt::query()->pluck('status', 'id')->all()];
    pyWebhook($type, ['id' => "evt_{$type->value}", ...$fields])->assertOk();

    expect(GatewayEvent::query()->where('provider_event_id', "evt_{$type->value}")->count())->toBe(1)
        ->and([Payment::query()->count(), PaymentAttempt::query()->pluck('status', 'id')->all()])->toEqual($state);
})->with(GatewayEventType::cases());

it('abandons a pending checkout on checkout_expired and stores other as ignored', function () {
    [, $account, $order, $attempt] = gwCheckout();

    pyWebhook(GatewayEventType::CHECKOUT_EXPIRED, ['order_id' => $order->id, 'attempt_id' => $attempt->id])->assertOk();
    pyWebhook(GatewayEventType::OTHER, ['account_id' => $account->id])->assertOk();

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::ABANDONED)
        ->and(GatewayEvent::query()->where('type', 'other')->sole()->status)->toBe(GatewayEventStatus::IGNORED);
});

it('refuses a bad or missing signature, storing nothing (FR-012)', function () {
    [, , $order, $attempt] = gwCheckout();
    Log::spy();

    pyWebhook(GatewayEventType::PAYMENT_SUCCEEDED, ['order_id' => $order->id], signature: 'forged')->assertStatus(400);
    $this->call('POST', '/api/billing/webhooks/fake', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"id":"x","type":"payment_succeeded"}')->assertStatus(400);

    expect(GatewayEvent::query()->count())->toBe(0)->and($order->fresh()->paid_at)->toBeNull();
    Log::shouldHaveReceived('warning')->twice();
});

it('answers 404 while no provider is configured, or for another provider', function () {
    pyWebhook(GatewayEventType::OTHER)->assertOk();

    $this->call('POST', '/api/billing/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();

    config(['billing.gateway.driver' => 'none']);
    pyWebhook(GatewayEventType::OTHER)->assertNotFound();
    $this->call('POST', '/api/billing/webhooks/none', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();
});

it('never undoes a payment with a later failure (FR-015)', function () {
    [, , $order, $attempt] = gwCheckout();

    pyPaidEvent($order, $attempt)->assertOk();
    pyWebhook(GatewayEventType::PAYMENT_FAILED, ['order_id' => $order->id, 'attempt_id' => $attempt->id, 'failure_reason' => 'late'])->assertOk();

    expect($order->fresh()->paid_at)->not->toBeNull()
        ->and($attempt->fresh()->status)->toBe(PaymentAttemptStatus::SUCCEEDED)
        ->and(GatewayEvent::query()->where('type', 'payment_failed')->sole()->status)->toBe(GatewayEventStatus::PROCESSED);
});

it('stores a wrong amount as a mismatch and an unknown order as unmatched, alerting both (FR-007)', function () {
    [, , $order, $attempt] = gwCheckout();

    pyPaidEvent($order, $attempt, ['amount_minor' => 1])->assertOk();
    pyPaidEvent($order, $attempt, ['currency' => 'USD', 'id' => 'evt_usd'])->assertOk();
    pyWebhook(GatewayEventType::PAYMENT_SUCCEEDED, ['order_id' => (string) str()->uuid(), 'amount_minor' => 1, 'currency' => 'EGP'])->assertOk();

    expect(GatewayEvent::query()->where('status', 'mismatch')->count())->toBe(2)
        ->and(GatewayEvent::query()->where('status', 'unmatched')->count())->toBe(1)
        ->and($order->fresh()->paid_at)->toBeNull();
    Notification::assertSentOnDemandTimes(PlatformAlertNotification::class, 3);
});

it('records refunds and disputes against the payment and changes nothing else (FR-016)', function () {
    [, $account, $order, $attempt] = gwCheckout();
    pyPaidEvent($order, $attempt)->assertOk();
    $payment = Payment::query()->where('order_id', $order->id)->sole();

    pyWebhook(GatewayEventType::REFUNDED, ['order_id' => $order->id])->assertOk();
    pyWebhook(GatewayEventType::DISPUTED, ['order_id' => $order->id])->assertOk();

    expect(GatewayEvent::query()->whereIn('type', ['refunded', 'disputed'])->pluck('payment_id')->unique()->all())->toBe([$payment->id])
        ->and($order->fresh()->paid_at)->not->toBeNull()
        ->and($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);
    Notification::assertSentOnDemandTimes(PlatformAlertNotification::class, 2);
});

it('marks an event failed and alerts once processing keeps throwing', function () {
    [, , $order, $attempt] = gwCheckout();
    Bus::fake([ProcessGatewayEventJob::class]);
    pyPaidEvent($order, $attempt, ['id' => 'evt_broken']);
    $event = GatewayEvent::query()->sole();

    (new ProcessGatewayEventJob($event->id))->failed(new RuntimeException('boom'));

    expect($event->fresh()->status)->toBe(GatewayEventStatus::FAILED)
        ->and($event->fresh()->error)->toBe('boom');
    Notification::assertSentOnDemandTimes(PlatformAlertNotification::class, 1);
});

it('pays the order named only by our attempt reference', function () {
    [, , $order, $attempt] = gwCheckout();

    pyWebhook(GatewayEventType::PAYMENT_SUCCEEDED, ['attempt_id' => $attempt->id, 'amount_minor' => $order->total_minor, 'currency' => $order->currency, 'reference' => 'pi_only_attempt'])->assertOk();

    expect(GatewayEvent::query()->sole()->status)->toBe(GatewayEventStatus::PROCESSED)
        ->and($order->fresh()->payment_reference)->toBe('pi_only_attempt');
});

it('records a second success for a paid order as a refund case, not a failure', function () {
    [$owner, , $order, $first] = gwCheckout();
    // A second page opens only once the first is about to close (spec 038, FR-002a).
    $this->travelTo($first->expires_at->copy()->subMinute());
    $second = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id'));

    pyPaidEvent($order, $first, ['id' => 'evt_a', 'reference' => 'pi_a'])->assertOk();
    pyPaidEvent($order, $second, ['id' => 'evt_b', 'reference' => 'pi_b'])->assertOk();

    expect($first->fresh()->status)->toBe(PaymentAttemptStatus::SUCCEEDED) // still pending, then paid
        ->and($second->fresh()->status)->toBe(PaymentAttemptStatus::SUCCEEDED)
        ->and($second->fresh()->failure_reason)->toBe('duplicate_payment')
        ->and(GatewayEvent::query()->pluck('status')->unique()->all())->toBe([GatewayEventStatus::PROCESSED])
        ->and(Payment::query()->where('order_id', $order->id)->sole()->reference)->toBe('pi_a');
    Notification::assertSentOnDemandTimes(PlatformAlertNotification::class, 1);
});
