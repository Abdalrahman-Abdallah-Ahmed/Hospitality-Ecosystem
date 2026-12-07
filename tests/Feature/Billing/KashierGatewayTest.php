<?php

use App\Exceptions\Billing\GatewayUnavailable;
use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\Drivers\KashierGateway;
use App\Services\Billing\Gateway\PaymentGateways;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
| Spec 038, US1, US2, US4: the Kashier driver opens a payment session for the
| order's exact total, asks Kashier for a session's result, and is configured
| per environment.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    ksKashier();
});

function kgSessionRequest(): HttpRequest
{
    $sent = Http::recorded(fn (HttpRequest $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v3/payment/sessions'));
    expect($sent)->toHaveCount(1);

    return $sent->first()[0];
}

it('opens a one-time Kashier session for the exact order total (FR-002, FR-003)', function () {
    $this->travelTo('2026-12-07 10:00:00');
    [$owner, $account] = pyActive();
    $order = pyRenew($account);

    $response = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated();
    $attempt = PaymentAttempt::findOrFail($response->json('body.attempt_id'));
    $request = kgSessionRequest();
    $body = $request->data();

    expect($request->url())->toBe('https://test-api.kashier.io/v3/payment/sessions')
        ->and($request->header('Authorization'))->toBe(['ks-secret-value-123'])
        ->and($request->header('api-key'))->toBe(['ks-api-value-456'])
        ->and($body['merchantId'])->toBe('MID-TEST-1')
        ->and($body['order'])->toBe($attempt->id)
        ->and($body['amount'])->toBe(KashierGateway::toDecimal((int) $order->total_minor, $order->currency))
        ->and($body['currency'])->toBe($order->currency)
        ->and($body['type'])->toBe('one-time')
        ->and($body['paymentType'])->toBe('credit')
        ->and($body['allowedMethods'])->toBe('card,wallet')
        ->and($body['enable3DS'])->toBeTrue()
        ->and($body)->not->toHaveKey('saveCard')
        ->and($body['retrieveSavedCard'])->toBeFalse()
        ->and($body['manualCapture'])->toBeFalse()
        ->and($body['maxFailureAttempts'])->toBe(3)
        ->and($body['failureRedirect'])->toBeTrue()
        ->and($body['expireAt'])->toBe(now()->addMinutes(30)->utc()->format('Y-m-d\TH:i:s.v\Z'))
        ->and($body['merchantRedirect'])->toBe('https://app.test/billing/return?attempt='.$attempt->id)
        ->and($body['customer'])->toBe(['email' => $owner->email, 'reference' => $account->id])
        ->and($body['display'])->toBe('en');

    expect($response->json('body.checkout_url'))->toStartWith('https://payments.kashier.io/session/')
        ->and($attempt->provider_session_id)->toBe('6553f2a1c3b4d5e6f7a8b9c0')
        ->and($attempt->expires_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('opens the page in the language the owner asks for, or their browser prefers', function (array $payload, array $headers, string $display) {
    [$owner, $account] = pyActive();
    $order = pyRenew($account);

    $this->withHeaders([...apiHeaders(), ...$headers])->actingAs($owner, 'sanctum')
        ->postJson("/api/subscription/orders/{$order->id}/pay", $payload)->assertCreated();

    expect(kgSessionRequest()->data()['display'])->toBe($display);
})->with([
    'asked for Arabic' => [['lang' => 'ar'], [], 'ar'],
    'asked for English' => [['lang' => 'en'], ['Accept-Language' => 'ar'], 'en'],
    'browser prefers Arabic' => [[], ['Accept-Language' => 'ar'], 'ar'],
    'browser prefers French' => [[], ['Accept-Language' => 'fr'], 'en'],
    'nothing said' => [[], [], 'en'],
]);

it('refuses an unknown page language', function () {
    [$owner, $account] = pyActive();
    $order = pyRenew($account);

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay", ['lang' => 'fr'])->assertStatus(422);
});

it('converts minor units to and from Kashier amounts exactly', function () {
    expect(KashierGateway::toDecimal(1, 'EGP'))->toBe('0.01')
        ->and(KashierGateway::toDecimal(99, 'EGP'))->toBe('0.99')
        ->and(KashierGateway::toDecimal(100, 'USD'))->toBe('1.00')
        ->and(KashierGateway::toDecimal(123456789, 'EGP'))->toBe('1234567.89')
        ->and(KashierGateway::toDecimal(1500, 'KWD'))->toBe('1.500')
        ->and(KashierGateway::toDecimal(1500, 'JPY'))->toBe('1500')
        ->and(KashierGateway::toMinor('1234567.89', 'EGP'))->toBe(123456789)
        ->and(KashierGateway::toMinor(1, 'EGP'))->toBe(100)
        ->and(KashierGateway::toMinor(3420.5, 'EGP'))->toBe(342050)
        ->and(KashierGateway::toMinor('0.1', 'EGP'))->toBe(10)
        ->and(KashierGateway::toMinor('1.5', 'KWD'))->toBe(1500)
        ->and(KashierGateway::toMinor('1.005', 'EGP'))->toBeNull()
        ->and(KashierGateway::toMinor('1.5', 'JPY'))->toBeNull()
        ->and(KashierGateway::toMinor('-1', 'EGP'))->toBeNull()
        ->and(KashierGateway::toMinor(null, 'EGP'))->toBeNull();
});

it('reads the session id from the page link when Kashier sends no id', function () {
    ksRespond('session', fn () => Http::response(['sessionUrl' => 'https://payments.kashier.io/session/abc123?mode=test']));
    [, , , $attempt] = ksCheckout();

    expect($attempt->fresh()->provider_session_id)->toBe('abc123');
});

it('answers provider unavailable and fails the attempt when Kashier refuses or cannot be reached (US1-5)', function (Closure $response) {
    ksRespond('session', $response);
    Log::spy();
    [$owner, $account] = pyActive();
    $order = pyRenew($account);

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertStatus(503)
        ->assertJsonPath('body.reason', 'payment_provider_unavailable');

    $attempt = PaymentAttempt::query()->sole();
    expect($attempt->status->value)->toBe('failed')
        ->and($attempt->failure_reason)->toBe('provider_unavailable');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => ! str_contains(json_encode($context), 'ks-secret-value-123'));
})->with([
    'error answer' => [fn () => Http::response(ksFixture('create-session-error'), 400)],
    'no page link' => [fn () => Http::response(['_id' => 'x'])],
    'unreachable' => [fn () => throw new ConnectionException('timeout')],
]);

it('uses the live host in live mode', function () {
    config(['billing.gateway.kashier.mode' => 'live']);
    ksCheckout();

    expect(kgSessionRequest()->url())->toBe('https://api.kashier.io/v3/payment/sessions');
});

it('accepts only the currencies Kashier sessions take (FR-004)', function () {
    $gateway = app(PaymentGateways::class)->driver('kashier');

    expect(collect(['EGP', 'USD', 'GBP', 'eur'])->every(fn ($c) => $gateway->supportsCurrency($c)))->toBeTrue()
        ->and($gateway->supportsCurrency('SAR'))->toBeFalse();
});

it('asks Kashier for a session result with the secret key (FR-009)', function () {
    [, , $order, $attempt] = ksCheckout();
    $result = ksFixture('session-payment-success');
    $result['data'] = [...$result['data'], 'merchantOrderId' => $attempt->id, 'amount' => KashierGateway::toDecimal((int) $order->total_minor, $order->currency), 'currency' => $order->currency];
    ksRespond('result', fn () => Http::response($result));

    $data = app(PaymentGateways::class)->driver('kashier')->fetchResult($attempt->fresh());

    $sent = Http::recorded(fn (HttpRequest $request) => $request->method() === 'GET')->first()[0];
    expect($sent->url())->toBe('https://test-api.kashier.io/v3/payment/sessions/6553f2a1c3b4d5e6f7a8b9c0/payment')
        ->and($sent->header('Authorization'))->toBe(['ks-secret-value-123'])
        ->and($data->type->value)->toBe('payment_succeeded')
        ->and($data->providerEventId)->toBe('pay:TX-249893963:SUCCESS')
        ->and($data->attemptId)->toBe($attempt->id)
        ->and($data->amountMinor)->toBe((int) $order->total_minor);
});

it('finds no result while the session has none, or Kashier does not know it', function (Closure $response) {
    [, , , $attempt] = ksCheckout();
    ksRespond('result', $response);

    expect(app(PaymentGateways::class)->driver('kashier')->fetchResult($attempt->fresh()))->toBeNull();
})->with([
    'no transaction' => [fn () => Http::response(ksFixture('session-payment-none'))],
    'pending' => [fn () => Http::response(['data' => ['status' => 'PENDING', 'history' => [['status' => 'PENDING', 'operation' => 'pay', 'transactionId' => 'TX-1']]]])],
    'only 3-D Secure' => [fn () => Http::response(['data' => ['status' => 'PENDING', 'history' => [['status' => 'SUCCESS', 'operation' => '3ds', 'transactionId' => 'TX-1']]]])],
    'not found' => [fn () => Http::response([], 404)],
]);

it('throws provider unavailable when the result cannot be read', function () {
    [, , , $attempt] = ksCheckout();
    ksRespond('result', fn () => Http::response([], 502));

    expect(fn () => app(PaymentGateways::class)->driver('kashier')->fetchResult($attempt->fresh()))->toThrow(GatewayUnavailable::class);
});

it('turns online payment off while a setting is missing, naming it but not any value (US4-2, FR-017)', function (string $setting, mixed $value) {
    config(["billing.gateway.kashier.{$setting}" => $value]);
    Log::spy();
    [$owner, $account] = pyActive();
    $order = pyRenew($account);

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertStatus(422)
        ->assertJsonPath('body.reason', 'online_payment_unavailable');
    $this->postJson('/api/billing/webhooks/kashier', [])->assertNotFound();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => $message === 'Kashier gateway is not configured.'
        && in_array($setting, $context['settings'], true)
        && ! str_contains(json_encode($context), 'ks-secret-value-123')
        && ! str_contains(json_encode($context), 'ks-api-value-456'));
})->with([
    'merchant id' => ['merchant_id', null],
    'secret key' => ['secret_key', ''],
    'api key' => ['api_key', null],
    'mode' => ['mode', 'staging'],
]);

it('leaves an incomplete session result to the webhook (review)', function (array $drop) {
    [, , $order, $attempt] = ksCheckout();
    $result = ksFixture('session-payment-success');
    $result['data'] = array_diff_key([...$result['data'], 'merchantOrderId' => $attempt->id, 'amount' => KashierGateway::toDecimal((int) $order->total_minor, $order->currency), 'currency' => $order->currency], array_flip($drop));
    ksRespond('result', fn () => Http::response($result));

    expect(app(PaymentGateways::class)->driver('kashier')->fetchResult($attempt->fresh()))->toBeNull();
})->with([
    'no amount' => [['amount']],
    'no currency' => [['currency']],
]);

it('takes the session id only from where it is known to be, else logs (review)', function () {
    Log::spy();
    ksRespond('session', fn () => Http::response(['sessionUrl' => 'https://payments.kashier.io/?sessionId=abc']));
    [, , , $attempt] = ksCheckout();

    expect($attempt->fresh()->provider_session_id)->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_starts_with($message, 'Kashier session id not found'));
});

it('opens a new page when the open one belongs to another provider (review)', function () {
    pyFake();
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated();

    ksKashier();
    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")
        ->assertCreated()
        ->assertJsonPath('body.reused', false);
    expect(kgSessionRequest()->data()['order'])->toBeString();
});

it('names the webhook only when APP_URL is public HTTPS', function (string $appUrl, ?string $sent) {
    config(['app.url' => $appUrl]);
    [$owner, $account] = pyActive();
    $order = pyRenew($account);

    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated();

    expect(kgSessionRequest()->data()['serverWebhook'] ?? null)->toBe($sent);
})->with([
    'public' => ['https://api.example.com', 'https://api.example.com/api/billing/webhooks/kashier'],
    'trailing slash' => ['https://api.example.com/', 'https://api.example.com/api/billing/webhooks/kashier'],
    'localhost' => ['http://localhost:8000', null],
    'loopback over https' => ['https://127.0.0.1', null],
    'plain http' => ['http://api.example.com', null],
]);

it('reads the paid transaction from the session history, keeping no card token or holder name', function () {
    [, , $order, $attempt] = ksCheckout();
    $result = ksFixture('session-payment-success');
    $result['data'] = [...$result['data'], 'merchantOrderId' => $attempt->id, 'amount' => (int) $order->total_minor / 100, 'currency' => $order->currency];
    ksRespond('result', fn () => Http::response($result));

    $data = app(PaymentGateways::class)->driver('kashier')->fetchResult($attempt->fresh());

    expect($data->type->value)->toBe('payment_succeeded')
        ->and($data->providerEventId)->toBe('pay:TX-249893963:SUCCESS')
        ->and($data->providerReference)->toBe('TX-249893963')
        ->and($data->amountMinor)->toBe((int) $order->total_minor)
        ->and($data->payload['card'])->toBe(['cardBrand' => 'Visa', 'maskedCard' => '450875******1019'])
        ->and(json_encode($data->payload))->not->toContain('tok-fixture-secret')
        ->not->toContain('ccv-fixture-secret')
        ->not->toContain('John Doe')
        ->not->toContain('owner@example.test');
});

it('reads a declined try from the session history as a failed payment', function () {
    [, , $order, $attempt] = ksCheckout();
    ksRespond('result', fn () => Http::response(['data' => [
        'status' => 'FAILED', 'merchantOrderId' => $attempt->id, 'amount' => (int) $order->total_minor / 100, 'currency' => $order->currency,
        'history' => [
            ['status' => 'FAILURE', 'operation' => 'pay', 'transactionId' => 'TX-DECLINED', 'transactionResponseCode' => '05', 'transactionResponseMessage' => ['en' => 'Do not honor']],
            ['status' => 'OPENED'],
        ],
    ]]));

    $data = app(PaymentGateways::class)->driver('kashier')->fetchResult($attempt->fresh());

    expect($data->type->value)->toBe('payment_failed')
        ->and($data->providerEventId)->toBe('pay:TX-DECLINED:FAILURE')
        ->and($data->failureReason)->toBe('05 Do not honor');
});
