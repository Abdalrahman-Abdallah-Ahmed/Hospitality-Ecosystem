<?php

use App\Enums\GatewayEventType;
use App\Enums\SubscriptionState;
use App\Models\PaymentAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 036, US7: super admins see payments, attempts, provider events and
| overdue accounts, and give an account in grace more time.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

/** An account in grace, and its overdue renewal. */
function boGrace(): array
{
    [$owner, $account] = pyActive();

    return [$owner, $account, pyGrace($account)];
}

it('extends grace with a reason, later only (FR-022, US7-1)', function () {
    [, $account] = boGrace();
    $endsAt = $account->subscription()->first()->grace_ends_at;
    $later = $endsAt->copy()->addDays(7);

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/accounts/{$account->id}/subscription/extend-grace", ['ends_at' => $endsAt->copy()->subDay()->toIso8601String(), 'reason' => 'x'])
        ->assertUnprocessable()->assertJsonPath('body.reason', 'grace_end_too_early');

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/accounts/{$account->id}/subscription/extend-grace", ['ends_at' => $later->toIso8601String(), 'reason' => 'Customer is wiring the money'])
        ->assertOk()
        ->assertJsonPath('body.billing.grace_ends_at', $later->toIso8601String());

    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.grace_extended']);

    $this->travelTo($endsAt->copy()->addHour());
    pyEnforce();
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::GRACE);

    $this->travelTo($later->copy()->addHour());
    pyEnforce();
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::BILLING_SUSPENDED);
});

it('refuses to extend grace for an account that is not in grace', function () {
    [, $account] = pyActive();

    blCall(knSuperAdmin(), 'POST', "/api/superadmin/accounts/{$account->id}/subscription/extend-grace", ['ends_at' => now()->addMonth()->toIso8601String(), 'reason' => 'x'])
        ->assertUnprocessable()->assertJsonPath('body.reason', 'grace_not_active');
});

it('lists overdue accounts with totals, dates and the manual suspension apart (US7-3)', function () {
    // Suspended first: each helper moves time on, and the job runs for every account.
    [, $suspended] = pyActive();
    pySuspend($suspended);
    spSuspend($suspended);
    [, $grace, $graceOrder] = boGrace();
    pyActive(); // in good standing, not listed

    $rows = collect(blCall(knSuperAdmin(), 'GET', '/api/superadmin/billing/overdue')->assertOk()->assertJsonPath('body.meta.total', 2)->json('body.data'));

    expect($rows->pluck('account_id')->all())->toEqualCanonicalizing([$grace->id, $suspended->id]);

    $row = $rows->firstWhere('account_id', $grace->id);
    expect($row['state'])->toBe('grace')
        ->and($row['overdue'][0]['total_minor'])->toBe($graceOrder->total_minor)
        ->and($row['manually_suspended'])->toBeFalse()
        ->and($rows->firstWhere('account_id', $suspended->id)['manually_suspended'])->toBeTrue();

    expect(blCall(knSuperAdmin(), 'GET', '/api/superadmin/billing/overdue?filter[state]=grace')->json('body.data'))->toHaveCount(1);

    // Totals in different currencies are never compared.
    blCall(knSuperAdmin(), 'GET', '/api/superadmin/billing/overdue?sort=-total')->assertUnprocessable()->assertJsonPath('body.reason', 'currency_required');
    expect(blCall(knSuperAdmin(), 'GET', '/api/superadmin/billing/overdue?sort=-total&filter[currency]=EGP&per_page=1')->assertOk()->assertJsonPath('body.meta.total', 2)->json('body.data'))->toHaveCount(1);

    blCall(knSuperAdmin(), 'GET', '/api/superadmin/accounts')->assertOk()
        ->assertJsonFragment(['billing_suspended_at' => $suspended->subscription()->first()->billing_suspended_at->toJSON()]);
});

it('shows attempts and provider events, platform-wide and per account (FR-027)', function () {
    pyFake();
    [$owner, $account, $order] = boGrace();
    $attempt = PaymentAttempt::findOrFail(blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->json('body.attempt_id'));
    pyPaidEvent($order, $attempt)->assertOk();
    pyWebhook(GatewayEventType::PAYMENT_SUCCEEDED, ['order_id' => (string) str()->uuid(), 'amount_minor' => 1, 'currency' => 'EGP'])->assertOk();

    blCall(knSuperAdmin(), 'GET', "/api/superadmin/accounts/{$account->id}/payment-attempts")->assertOk()->assertJsonPath('body.data.0.id', $attempt->id);
    blCall(knSuperAdmin(), 'GET', "/api/superadmin/accounts/{$account->id}/gateway-events")->assertOk()->assertJsonCount(1, 'body.data');

    $unmatched = blCall(knSuperAdmin(), 'GET', '/api/superadmin/gateway-events?filter[status]=unmatched')->assertOk()->assertJsonCount(1, 'body.data')->json('body.data.0');
    expect($unmatched)->not->toHaveKey('payload');

    blCall(knSuperAdmin(), 'GET', "/api/superadmin/gateway-events/{$unmatched['id']}")->assertOk()->assertJsonPath('body.payload.type', 'payment_succeeded');
});

it('shows a Kashier attempt and its event to super admins only (spec 038, US5)', function () {
    ksKashier();
    [$owner, $account] = pyActive();
    $order = pyRenew($account);
    $attemptId = blCall($owner, 'POST', "/api/subscription/orders/{$order->id}/pay")->assertCreated()->json('body.attempt_id');
    ksWebhook(ksEvent(PaymentAttempt::findOrFail($attemptId), $order))->assertOk();

    blCall(knSuperAdmin(), 'GET', "/api/superadmin/accounts/{$account->id}/payment-attempts")
        ->assertOk()
        ->assertJsonPath('body.data.0.provider', 'kashier')
        ->assertJsonPath('body.data.0.provider_session_id', '6553f2a1c3b4d5e6f7a8b9c0')
        ->assertJsonPath('body.data.0.status', 'succeeded')
        ->assertJsonPath('body.data.0.expires_at', PaymentAttempt::findOrFail($attemptId)->expires_at->toIso8601String());

    $event = blCall(knSuperAdmin(), 'GET', "/api/superadmin/accounts/{$account->id}/gateway-events")->assertOk()->json('body.data.0');
    expect($event['provider_event_id'])->toBe('pay:TX-249893963:SUCCESS');
    blCall(knSuperAdmin(), 'GET', "/api/superadmin/gateway-events/{$event['id']}")
        ->assertJsonPath('body.payload.card', ['cardBrand' => 'Visa', 'maskedCard' => '450875******1019']);

    // The payment list shows the payment reference (spec 036); nothing else of Kashier's.
    $payments = blCall($owner, 'GET', '/api/subscription/payments')->getContent();
    $attempt = blCall($owner, 'GET', "/api/subscription/payment-attempts/{$attemptId}")->getContent();
    expect($payments.$attempt)->not->toContain('kashier')
        ->and($payments.$attempt)->not->toContain('6553f2a1c3b4d5e6f7a8b9c0')
        ->and($attempt)->not->toContain('TX-249893963');
});

it('refuses a hotel admin on every collection route', function () {
    [$owner, $account] = boGrace();

    foreach ([
        ['GET', '/api/superadmin/billing/overdue'],
        ['GET', '/api/superadmin/gateway-events'],
        ['GET', "/api/superadmin/accounts/{$account->id}/payments"],
        ['GET', "/api/superadmin/accounts/{$account->id}/payment-attempts"],
        ['GET', "/api/superadmin/accounts/{$account->id}/gateway-events"],
        ['POST', "/api/superadmin/accounts/{$account->id}/subscription/extend-grace"],
    ] as [$method, $uri]) {
        blCall($owner, $method, $uri)->assertForbidden();
    }
});
