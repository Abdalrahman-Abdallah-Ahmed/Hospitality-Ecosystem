<?php

use App\Contracts\Billing\PaymentGateway;
use App\Enums\GatewayEventType;
use App\Enums\PaymentAttemptStatus;
use App\Enums\QueueLane;
use App\Exceptions\Billing\GatewayUnavailable;
use App\Jobs\Billing\RefreshPendingPaymentAttemptsJob;
use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\Drivers\FakeGateway;
use App\Services\Billing\Gateway\GatewayEventData;
use App\Services\Billing\PaymentAttempts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 038, FR-009, FR-010: every five minutes, pending attempts are checked
| with the provider, and those long past their page's expiry are abandoned.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'ops.alert_email' => 'ops@example.test']);
    Notification::fake();
    pyFake();
});

function rjRun(): void
{
    $job = new RefreshPendingPaymentAttemptsJob;
    $job->handle(app(PaymentAttempts::class), app(PaymentGateway::class));
}

function rjCheckout(): array
{
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    $attempt = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id'));

    return [$order, $attempt];
}

it('runs on the default lane', function () {
    expect((new RefreshPendingPaymentAttemptsJob)->queue)->toBe(QueueLane::DEFAULT->value);
});

it('pays an order whose provider reports success though no webhook came', function () {
    [$order, $attempt] = rjCheckout();
    FakeGateway::willReport(GatewayEventType::PAYMENT_SUCCEEDED, [
        'attempt_id' => $attempt->id, 'order_id' => $order->id, 'amount_minor' => $order->total_minor, 'currency' => $order->currency, 'reference' => 'fake_tx_2',
    ]);

    rjRun();

    expect($order->fresh()->paid_at)->not->toBeNull()
        ->and($attempt->fresh()->status)->toBe(PaymentAttemptStatus::SUCCEEDED);
});

it('abandons attempts with no result a day after their page closed, without asking (FR-010)', function () {
    [$order, $attempt] = rjCheckout();
    $this->travelTo($attempt->expires_at->copy()->addHours(24)->addMinute());

    rjRun();

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::ABANDONED)
        ->and(FakeGateway::$fetches)->toBe(0);

    pyPaidEvent($order, $attempt)->assertOk();
    expect($order->fresh()->paid_at)->not->toBeNull();
});

it('keeps checking within the day after the page closed', function () {
    [, $attempt] = rjCheckout();
    $this->travelTo($attempt->expires_at->copy()->addHours(23));

    rjRun();

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::PENDING)
        ->and(FakeGateway::$fetches)->toBe(1);
});

it('abandons an attempt with no page expiry a day after it started', function () {
    [, $attempt] = rjCheckout();
    $attempt->update(['expires_at' => null]);
    $this->travelTo($attempt->created_at->copy()->addHours(24)->addMinute());

    rjRun();

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::ABANDONED);
});

it('keeps checking a declined attempt whose page took more tries (review)', function () {
    [$order, $attempt] = rjCheckout();
    $attempt->update(['status' => PaymentAttemptStatus::FAILED, 'failure_reason' => '05 Do not honour', 'completed_at' => now()]);
    FakeGateway::willReport(GatewayEventType::PAYMENT_SUCCEEDED, [
        'attempt_id' => $attempt->id, 'order_id' => $order->id, 'amount_minor' => $order->total_minor, 'currency' => $order->currency, 'reference' => 'fake_tx_4',
    ]);

    rjRun();

    expect($order->fresh()->paid_at)->not->toBeNull()
        ->and($attempt->fresh()->status)->toBe(PaymentAttemptStatus::SUCCEEDED);
});

it('leaves final attempts alone', function () {
    [, $attempt] = rjCheckout();
    $attempt->update(['status' => PaymentAttemptStatus::FAILED, 'completed_at' => now()]);
    // Its page closed days ago: past the check window.
    $this->travelTo(now()->addDays(3));

    rjRun();

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::FAILED)
        ->and(FakeGateway::$fetches)->toBe(0);
});

it('goes on with the other attempts when the provider fails for one', function () {
    [, $first] = rjCheckout();
    [$order, $second] = rjCheckout();
    // The second renewal moved the clock a period on: keep the first page in its check window.
    $first->update(['expires_at' => now()->addHour()]);
    app()->bind(PaymentGateway::class, fn () => new class($order, $second) extends FakeGateway
    {
        public function __construct(private $order, private PaymentAttempt $paid) {}

        public function fetchResult(PaymentAttempt $attempt): ?GatewayEventData
        {
            FakeGateway::$fetches++;

            if ($attempt->id !== $this->paid->id) {
                throw new GatewayUnavailable;
            }

            return new GatewayEventData('evt_second', GatewayEventType::PAYMENT_SUCCEEDED, $this->order->id, $attempt->id, null, (int) $this->order->total_minor, $this->order->currency, 'fake_tx_3');
        }
    });

    rjRun();

    expect(FakeGateway::$fetches)->toBe(2)
        ->and($first->fresh()->status)->toBe(PaymentAttemptStatus::PENDING)
        ->and($order->fresh()->paid_at)->not->toBeNull();
});

it('does nothing while no provider is configured', function () {
    [, $attempt] = rjCheckout();
    config(['billing.gateway.driver' => 'none']);
    $this->travelTo(now()->addDays(3));

    rjRun();

    expect($attempt->fresh()->status)->toBe(PaymentAttemptStatus::PENDING);
});
