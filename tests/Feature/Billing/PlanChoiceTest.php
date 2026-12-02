<?php

use App\Enums\OrderKind;
use App\Enums\SubscriptionState;
use App\Enums\UserRole;
use App\Events\Billing\SubscriptionPeriodStarted;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\Order;
use App\Models\PlanVersion;
use App\Models\User;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\SubscriptionPayments;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

/*
| Spec 034, US2: the owner picks a plan; it starts once its first order is paid.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function pcSuperAdmin($test)
{
    return $test->withHeaders(apiHeaders())->actingAs(User::factory()->role(UserRole::SUPER_ADMIN)->create(), 'sanctum');
}

it('records a pending choice and a first order, leaving the trial running (US2-1, US2-2)', function () {
    [$owner, $account] = blAccount([12, 45]);
    $version = blPlan('starter', [100_000, 200_000, 300_000], credits: 1500);

    $body = blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $version->plan_id])
        ->assertCreated()
        ->assertJsonPath('body.state', 'trial')
        ->assertJsonPath('body.pending_choice.plan.code', 'starter')
        ->assertJsonPath('body.pending_choice.currency', 'EGP')
        ->json('body');

    $order = Order::with('lines')->findOrFail($body['pending_choice']['order_id']);

    expect($order->kind)->toBe(OrderKind::FIRST_PERIOD)
        ->and($order->lines->pluck('net_minor', 'room_count')->all())->toBe([12 => 100_000, 45 => 200_000])
        ->and($order->net_minor)->toBe(300_000)
        ->and($order->vat_minor)->toBe(42_000)
        ->and($order->total_minor)->toBe(342_000)
        ->and($body['pending_choice']['total_minor'])->toBe(342_000);

    $snapshot = $account->subscription->fresh()->pending_terms;
    expect($snapshot['plan_version'])->toBe(1)
        ->and($snapshot['credit_rates'])->toBe(['ai_messages' => 1])
        ->and($snapshot)->toHaveKeys(['credit_rate_set_id', 'credit_rate_set_version']);
});

it('activates the plan when the first order is paid (US2-1a, US2-3)', function () {
    Event::fake([SubscriptionPeriodStarted::class]);
    [$owner, $account] = blAccount();
    $version = blPlan('starter', credits: 1500);
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $version->plan_id])->assertCreated();
    $order = $account->subscription->fresh()->pendingOrder;

    $this->travelTo(now()->addHours(2));
    pcSuperAdmin($this)->postJson("/api/superadmin/orders/{$order->id}/mark-paid", ['reference' => 'bank-123'])->assertOk();

    $subscription = $account->subscription->fresh();
    expect($subscription->state)->toBe(SubscriptionState::ACTIVE)
        ->and($subscription->period_anchor_at->equalTo($order->fresh()->paid_at))->toBeTrue()
        ->and($subscription->currentPeriod->ends_at->equalTo($subscription->period_anchor_at->copy()->addMonthNoOverflow()))->toBeTrue()
        ->and($subscription->currentPeriod->included_credits)->toBe(1500)
        ->and($subscription->currentPeriod->order_id)->toBe($order->id)
        ->and($subscription->pending_order_id)->toBeNull();

    Event::assertDispatched(SubscriptionPeriodStarted::class, fn ($event) => $event->activation && $event->period->included_credits === 1500);
});

it('voids an unpaid choice when the owner chooses again (US2-1b)', function () {
    [$owner, $account] = blAccount();
    $starter = blPlan('starter');
    $pro = blPlan('pro', [150_000, 250_000, 350_000]);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $starter->plan_id])->assertCreated();
    $first = $account->subscription->fresh()->pendingOrder;
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $pro->plan_id])->assertCreated();

    expect($first->fresh()->isVoided())->toBeTrue()
        ->and($account->subscription->fresh()->pending_plan_version_id)->toBe($pro->id);
});

it('keeps an unpaid choice payable after the trial expires (US2-1c)', function () {
    [$owner, $account] = blAccount();
    $version = blPlan('starter');
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $version->plan_id])->assertCreated();

    $this->travelTo(now()->addDays(15));
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED);

    app(SubscriptionPayments::class)->confirmPaid($account->subscription->fresh()->pendingOrder, 'late');

    expect($account->subscription->fresh()->state)->toBe(SubscriptionState::ACTIVE);
});

it('lets a super admin activate a deal without payment (US2-1d)', function () {
    [, $account] = blAccount();
    $version = blPlan('starter');

    $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN)->create();

    $this->withHeaders(apiHeaders())->actingAs($superAdmin, 'sanctum')->postJson("/api/superadmin/accounts/{$account->id}/subscription/plan", [
        'plan_version_id' => $version->id,
        'activate_without_payment' => true,
    ])->assertCreated()->assertJsonPath('body.state', 'active');

    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.activated_without_payment', 'actor_id' => $superAdmin->id]);
});

it('treats a repeated payment as done and refuses a conflicting one (U1)', function () {
    [$owner, $account] = blAccount();
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('starter')->plan_id])->assertCreated();
    $order = $account->subscription->fresh()->pendingOrder;

    pcSuperAdmin($this)->postJson("/api/superadmin/orders/{$order->id}/mark-paid", ['reference' => 'r1'])->assertOk();
    pcSuperAdmin($this)->postJson("/api/superadmin/orders/{$order->id}/mark-paid", ['reference' => 'r1'])->assertOk();
    pcSuperAdmin($this)->postJson("/api/superadmin/orders/{$order->id}/mark-paid", ['reference' => 'r2'])->assertStatus(409);

    expect($account->subscription->fresh()->periods()->count())->toBe(1);
});

it('refuses a voided order as payment', function () {
    [$owner, $account] = blAccount();
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('starter')->plan_id])->assertCreated();
    $first = $account->subscription->fresh()->pendingOrder;
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('pro')->plan_id])->assertCreated();

    pcSuperAdmin($this)->postJson("/api/superadmin/orders/{$first->id}/mark-paid", ['reference' => 'x'])->assertStatus(409);
});

it('refuses a retired plan, an unknown plan and the same plan', function () {
    [$owner, $account] = blAccount();
    $version = blPlan('starter');
    $retired = blPlan('old');
    app(PlanCatalogue::class)->retire($retired->plan);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $retired->plan_id])->assertStatus(422);
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => (string) Str::uuid()])->assertStatus(422);

    blActivate($account, $version);
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $version->plan_id])->assertStatus(422);
});

it('refuses a self-serve change to a plan in another currency', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('starter'));

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('usd', [1, 2, 3], currency: 'USD')->plan_id])
        ->assertStatus(422);
});

it('lists published plans without credit rates', function () {
    [$owner] = blAccount();
    blPlan('starter');

    $plan = blCall($owner, 'GET', '/api/plans')->assertOk()->json('body.data.0');

    expect($plan)->toHaveKeys(['id', 'code', 'currency', 'bands', 'included_credits'])
        ->not->toHaveKey('credit_rates');
});

it('lists and shows the account orders', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('starter'));
    $order = PlanVersion::first() ? $account->subscription->fresh()->currentPeriod->order : null;

    blCall($owner, 'GET', '/api/subscription/orders')->assertOk()->assertJsonPath('body.data.0.id', $order->id);
    blCall($owner, 'GET', "/api/subscription/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('body.lines.0.room_count', 12)
        ->assertJsonPath('body.vat_rate', '0.1400');
});
