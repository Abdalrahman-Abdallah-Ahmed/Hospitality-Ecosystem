<?php

use App\Enums\GatewayEventType;
use App\Enums\PaymentAttemptStatus;
use App\Enums\SubscriptionState;
use App\Enums\UserRole;
use App\Jobs\Billing\ProcessGatewayEventJob;
use App\Models\GatewayEvent;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Billing\Gateway\Drivers\FakeGateway;
use App\Services\Billing\Gateway\Drivers\KashierGateway;
use App\Services\Billing\GatewayEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
| Spec 038, US2: the screen the owner returns to reads one attempt. A pending
| attempt is checked with the provider first, so a payment shows as paid even
| before its webhook; nothing the browser brings back pays anything.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'ops.alert_email' => 'ops@example.test']);
    Notification::fake();
    pyFake();
});

function asCheckout(): array
{
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    $attempt = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id'));

    return [$owner, $account, $order, $attempt];
}

function asReportPaid($order, PaymentAttempt $attempt, string $id = 'evt_paid'): void
{
    FakeGateway::willReport(GatewayEventType::PAYMENT_SUCCEEDED, [
        'id' => $id, 'attempt_id' => $attempt->id, 'order_id' => $order->id,
        'amount_minor' => $order->total_minor, 'currency' => $order->currency, 'reference' => 'fake_tx_1',
    ]);
}

it('shows a pending attempt with its open page to the owner and other admins (FR-008)', function () {
    [$owner, , $order, $attempt] = asCheckout();
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $owner->hotel_id, 'hotel_group_id' => $owner->hotel_group_id]);

    foreach ([$owner, $admin] as $user) {
        blCall($user, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")
            ->assertOk()
            ->assertJsonPath('body.attempt_id', $attempt->id)
            ->assertJsonPath('body.order_id', $order->id)
            ->assertJsonPath('body.status', 'pending')
            ->assertJsonPath('body.failure_reason', null)
            ->assertJsonPath('body.order_paid', false)
            ->assertJsonPath('body.checkout_url', $attempt->checkout_url)
            ->assertJsonMissingPath('body.provider')
            ->assertJsonMissingPath('body.provider_session_id')
            ->assertJsonMissingPath('body.payload');
    }
});

it('refuses employees and keeps one account out of another account attempts', function () {
    [$owner, , , $attempt] = asCheckout();
    [$other] = pyActive();
    $employee = User::factory()->role(UserRole::EMPLOYEE)->create(['hotel_id' => $owner->hotel_id, 'hotel_group_id' => $owner->hotel_group_id]);

    blCall($employee, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->assertForbidden();
    blCall($other, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->assertNotFound();
    blCall($owner, 'GET', '/api/subscription/payment-attempts/'.str()->uuid())->assertNotFound();
});

it('settles a pending attempt by asking the provider, once with its later webhook (US2-2, FR-014a)', function () {
    [$owner, $account, $order, $attempt] = asCheckout();
    asReportPaid($order, $attempt);

    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")
        ->assertOk()
        ->assertJsonPath('body.status', 'succeeded')
        ->assertJsonPath('body.order_paid', true)
        ->assertJsonPath('body.checkout_url', null);

    expect($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);

    pyPaidEvent($order, $attempt, ['id' => 'evt_paid', 'reference' => 'fake_tx_1'])->assertOk();

    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and(GatewayEvent::query()->count())->toBe(1);
});

it('asks the provider at most once per 10 seconds per attempt', function () {
    [$owner, , , $attempt] = asCheckout();

    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->assertOk();
    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->assertOk();
    expect(FakeGateway::$fetches)->toBe(1);

    $this->travel(11)->seconds();
    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->assertOk();
    expect(FakeGateway::$fetches)->toBe(2);
});

it('still answers pending while the provider cannot be reached', function () {
    ksKashier();
    [$owner, , , $attempt] = ksCheckout();
    ksRespond('result', fn () => throw new ConnectionException('timeout'));

    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")
        ->assertOk()
        ->assertJsonPath('body.status', 'pending');
});

it('settles a Kashier attempt from Kashier\'s session result', function () {
    ksKashier();
    [$owner, , $order, $attempt] = ksCheckout();
    $result = ksFixture('session-payment-success');
    $result['data'] = [...$result['data'], 'merchantOrderId' => $attempt->id, 'amount' => KashierGateway::toDecimal((int) $order->total_minor, $order->currency), 'currency' => $order->currency];
    ksRespond('result', fn () => Http::response($result));

    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->assertJsonPath('body.status', 'succeeded');
    ksWebhook(ksEvent($attempt, $order))->assertOk();

    expect(Payment::query()->where('order_id', $order->id)->sole()->reference)->toBe('TX-249893963')
        ->and(GatewayEvent::query()->sole()->provider_event_id)->toBe('pay:TX-249893963:SUCCESS');
});

it('never pays from what the browser brings back from the provider (FR-007)', function () {
    [$owner, , $order, $attempt] = asCheckout();

    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}?paymentStatus=SUCCESS&transactionId=TX-1&signature=abc&merchantOrderId={$attempt->id}")
        ->assertOk()
        ->assertJsonPath('body.status', 'pending');

    expect($order->fresh()->paid_at)->toBeNull()
        ->and(Payment::query()->where('order_id', $order->id)->count())->toBe(0);
});

it('shows why a payment failed', function (string $reason, string $text) {
    [$owner, , , $attempt] = asCheckout();
    // Its page has closed, so it is not offered again.
    $attempt->update(['status' => PaymentAttemptStatus::FAILED, 'failure_reason' => $reason, 'completed_at' => now(), 'expires_at' => now()->subMinute()]);

    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")
        ->assertJsonPath('body.status', 'failed')
        ->assertJsonPath('body.failure_reason', $text)
        ->assertJsonPath('body.checkout_url', null);
})->with([
    'declined' => ['05 Do not honour', 'The payment did not go through. You can try again. (05 Do not honour)'],
    'provider down' => ['provider_unavailable', 'The payment provider cannot be reached. Please try again in a few minutes.'],
]);

it('works while the account is billing-suspended', function () {
    [$owner, $account] = pyActive();
    $order = pySuspend($account);
    $attempt = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated()->json('body.attempt_id'));

    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->assertOk();
});

it('hands an event to the job when applying it at once fails (review)', function () {
    [$owner, , $order, $attempt] = asCheckout();
    asReportPaid($order, $attempt);
    Bus::fake([ProcessGatewayEventJob::class]);
    app()->instance(GatewayEvents::class, Mockery::mock(GatewayEvents::class, fn ($mock) => $mock->shouldReceive('applyLocked')->andThrow(new RuntimeException('deadlock'))));

    blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attempt->id}")->assertOk()->assertJsonPath('body.status', 'pending');

    Bus::assertDispatched(ProcessGatewayEventJob::class);
    expect(GatewayEvent::query()->sole()->status->value)->toBe('received');
});

it('does not settle anything from a support session (review)', function () {
    [$owner, , $order, $attempt] = asCheckout();
    asReportPaid($order, $attempt);
    $token = impersonationTokenFor($this, User::factory()->role(UserRole::SUPER_ADMIN)->create(), $owner);

    app('auth')->forgetGuards();
    $this->withHeaders([...apiHeaders(), 'Authorization' => "Bearer {$token}"])
        ->getJson("/api/subscription/payment-attempts/{$attempt->id}")
        ->assertOk()
        ->assertJsonPath('body.status', 'pending');

    expect(FakeGateway::$fetches)->toBe(0)
        ->and($order->fresh()->paid_at)->toBeNull();
});
