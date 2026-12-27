<?php

use App\Contracts\Billing\PaymentGateway;
use App\Enums\GatewayEventType;
use App\Exceptions\Billing\InvalidGatewaySignature;
use App\Exceptions\Billing\OnlinePaymentUnavailable;
use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\Drivers\FakeGateway;
use App\Services\Billing\Gateway\Drivers\KashierGateway;
use App\Services\Billing\Gateway\Drivers\NullGateway;
use App\Services\Billing\Gateway\PaymentGateways;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/*
| Spec 036, FR-001–FR-003, SC-007: both shipped drivers keep the same contract,
| and the driver is chosen by configuration alone.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function gcAttempt(): array
{
    [, $account] = pyActive();
    $order = pyRenew($account);
    $attempt = PaymentAttempt::create([
        'hotel_group_id' => $account->id, 'order_id' => $order->id, 'provider' => 'fake',
        'trigger' => 'checkout', 'status' => 'pending',
    ]);

    return [$account, $order, $attempt];
}

it('picks the driver from configuration, none by default', function () {
    expect(app(PaymentGateway::class))->toBeInstanceOf(NullGateway::class);

    pyFake();

    expect(app(PaymentGateway::class))->toBeInstanceOf(FakeGateway::class);
});

it('answers every payment action with online_payment_unavailable on the none driver', function () {
    [, $order, $attempt] = gcAttempt();
    $gateway = app(PaymentGateways::class)->driver('none');

    expect(fn () => $gateway->checkout($order, $attempt, 'https://app.test', 'en'))->toThrow(OnlinePaymentUnavailable::class)
        ->and(fn () => $gateway->parseWebhook(Request::create('/', 'POST')))->toThrow(OnlinePaymentUnavailable::class)
        ->and($gateway->supportsCurrency('EGP'))->toBeFalse();
});

it('returns checkout sessions from the fake driver', function () {
    [, $order, $attempt] = gcAttempt();
    $gateway = app(PaymentGateways::class)->driver('fake');

    expect($gateway->checkout($order, $attempt, 'https://app.test', 'en')->url)->toContain($attempt->id);
});

it('offers no way to save a card or charge one without the owner', function () {
    $methods = array_map(fn (ReflectionMethod $m) => $m->getName(), (new ReflectionClass(PaymentGateway::class))->getMethods());

    // fetchResult (spec 038) only reads the result of a page the owner paid on.
    expect($methods)->toEqualCanonicalizing(['name', 'available', 'supportsCurrency', 'checkout', 'parseWebhook', 'fetchResult', 'receiptUrl']);
});

it('round-trips a signed fake event and refuses a tampered one', function () {
    $gateway = app(PaymentGateways::class)->driver('fake');
    [$body, $headers] = FakeGateway::event(GatewayEventType::PAYMENT_SUCCEEDED, ['id' => 'evt_1', 'amount_minor' => 500, 'currency' => 'EGP']);

    $request = Request::create('/', 'POST', server: ['HTTP_X_FAKE_SIGNATURE' => $headers[FakeGateway::SIGNATURE_HEADER]], content: $body);
    $event = $gateway->parseWebhook($request);

    expect($event->providerEventId)->toBe('evt_1')
        ->and($event->type)->toBe(GatewayEventType::PAYMENT_SUCCEEDED)
        ->and($event->amountMinor)->toBe(500);

    $tampered = Request::create('/', 'POST', server: ['HTTP_X_FAKE_SIGNATURE' => $headers[FakeGateway::SIGNATURE_HEADER]], content: str_replace('500', '1', $body));

    expect(fn () => $gateway->parseWebhook($tampered))->toThrow(InvalidGatewaySignature::class);
});

it('refuses the fake driver in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new PaymentGateways(app()))->driver('fake'))->toThrow(RuntimeException::class);
});

it('picks the kashier driver from configuration (spec 038)', function () {
    ksKashier();

    expect(app(PaymentGateway::class))->toBeInstanceOf(KashierGateway::class)
        ->and(app(PaymentGateway::class)->available())->toBeTrue();
});

it('answers fetchResult on every driver: unavailable, nothing yet, or what the test set (spec 038)', function () {
    [, , $attempt] = gcAttempt();
    $gateways = app(PaymentGateways::class);

    expect(fn () => $gateways->driver('none')->fetchResult($attempt))->toThrow(OnlinePaymentUnavailable::class)
        ->and($gateways->driver('fake')->fetchResult($attempt))->toBeNull();

    FakeGateway::willReport(GatewayEventType::PAYMENT_FAILED, ['id' => 'evt_x', 'attempt_id' => $attempt->id]);
    $data = $gateways->driver('fake')->fetchResult($attempt);

    expect($data->providerEventId)->toBe('evt_x')
        ->and($data->type)->toBe(GatewayEventType::PAYMENT_FAILED);

    ksKashier();
    expect($gateways->driver('kashier')->fetchResult($attempt))->toBeNull();
});
