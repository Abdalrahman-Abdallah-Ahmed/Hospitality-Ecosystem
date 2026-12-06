<?php

use App\Enums\PaymentMethodKind;
use App\Enums\SubscriptionState;
use App\Models\Payment;
use App\Services\Billing\Orders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, US4: a super admin records a payment received outside the gateway,
| through the same confirmation as an online payment.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

it('records a bank transfer that lifts a billing suspension (US4-1)', function () {
    [, $account] = pyActive();
    $order = pySuspend($account);

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$order->id}/payments", [
        'method' => 'bank_transfer', 'reference' => 'CIB-2026-1201', 'received_at' => now()->subDay()->toDateString(), 'note' => 'Wire from the owner',
    ])
        ->assertCreated()
        ->assertJsonPath('body.payment.method', 'bank_transfer')
        ->assertJsonPath('body.payment.reference', 'CIB-2026-1201');

    $payment = Payment::query()->where('order_id', $order->id)->sole();

    expect($payment->method)->toBe(PaymentMethodKind::BANK_TRANSFER)
        ->and($payment->received_at->isSameDay(now()->subDay()))->toBeTrue()
        ->and($payment->note)->toBe('Wire from the owner')
        ->and($payment->recorded_by)->not->toBeNull()
        ->and($order->fresh()->paid_at->isSameDay(now()))->toBeTrue()
        ->and($account->subscription()->first()->state)->toBe(SubscriptionState::ACTIVE);

    blCall(knSuperAdmin(), 'GET', "/api/superadmin/accounts/{$account->id}/payments")
        ->assertOk()
        ->assertJsonPath('body.data.0.reference', 'CIB-2026-1201')
        ->assertJsonPath('body.data.0.recorded_by', $payment->recorded_by);
});

it('is idempotent per reference and refuses another reference or a voided order (US4-2, US4-3)', function () {
    [, $account] = pyActive();
    $order = pyRenew($account);
    $body = ['method' => 'cash', 'reference' => 'R-1', 'received_at' => now()->toDateString()];

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$order->id}/payments", $body)->assertCreated();
    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$order->id}/payments", $body)->assertOk();
    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$order->id}/payments", [...$body, 'reference' => 'R-2'])->assertStatus(409);

    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(1);

    $other = pyRenew($account);
    app(Orders::class)->void($other, 'waived', knSuperAdmin());
    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$other->id}/payments", $body)->assertStatus(409);
});

it('validates the method and the received date', function () {
    [, $account] = pyActive();
    $order = pyRenew($account);

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$order->id}/payments", ['method' => 'gateway', 'reference' => 'x', 'received_at' => now()->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors('method');
    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$order->id}/payments", ['method' => 'cash', 'reference' => 'x', 'received_at' => now()->addDays(2)->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors('received_at');
});

it('refuses a hotel admin', function () {
    [$owner, $account] = pyActive();
    $order = pyRenew($account);

    blCall($owner, 'POST', "/api/superadmin/orders/{$order->id}/payments", ['method' => 'cash', 'reference' => 'x', 'received_at' => now()->toDateString()])
        ->assertForbidden();
});

it('accepts a time earlier today as the received date', function () {
    [, $account] = pyActive();
    $order = pyRenew($account);
    $this->travelTo(now()->setTime(15, 0));

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/orders/{$order->id}/payments", ['method' => 'cash', 'reference' => 'R-9', 'received_at' => now()->setTime(10, 30)->toIso8601String()])
        ->assertCreated();
});

it('shows each order payment state in the super-admin order list', function () {
    pyFake();
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated();

    $row = collect(blCall(knSuperAdmin(), 'GET', "/api/superadmin/accounts/{$account->id}/orders")->assertOk()->json('body.data'))->firstWhere('id', $order->id);

    expect($row['payment_in_progress'])->toBeTrue()->and($row['payment'])->toBeNull();
});
