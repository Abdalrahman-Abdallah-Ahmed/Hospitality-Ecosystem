<?php

use App\Enums\CreditGrantSource;
use App\Enums\MeterFeature;
use App\Enums\OrderKind;
use App\Enums\PlanStatus;
use App\Enums\SubscriptionState;
use App\Enums\UserRole;
use App\Models\CreditGrant;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Models\TopupPack;
use App\Models\User;
use App\Services\Billing\CreditLedger;
use App\Services\Billing\Orders;
use App\Services\Billing\SubscriptionRevenue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 035, US6: the owner of an active account buys a top-up pack; its
| credits are added once, when the order is paid.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function tpPack(array $attributes = []): TopupPack
{
    return TopupPack::create([
        'name' => '500 credits',
        'credits' => 500,
        'price_minor' => 25_000,
        'currency' => 'EGP',
        'validity_months' => 12,
        'status' => PlanStatus::PUBLISHED,
        ...$attributes,
    ]);
}

function tpActiveOwner(): array
{
    [$owner, $account, $hotels] = blAccount();
    blActivate($account, blPlan('starter', credits: 100));

    return [$owner, $account, $hotels];
}

it('orders a top-up for the owner and grants it once paid (US6-1, US6-2)', function () {
    [$owner, $account] = tpActiveOwner();
    $pack = tpPack();
    $before = crAvailable($account);

    blCall($owner, 'GET', '/api/topup-packs')->assertOk()->assertJsonPath('body.data.0.id', $pack->id);

    $orderId = blCall($owner, 'POST', '/api/subscription/topups', ['topup_pack_id' => $pack->id])
        ->assertCreated()
        ->assertJsonPath('body.kind', 'topup')
        ->assertJsonPath('body.net_minor', 25_000)
        ->assertJsonPath('body.vat_minor', 3_500)
        ->assertJsonPath('body.total_minor', 28_500)
        ->assertJsonPath('body.topup.credits', 500)
        ->json('body.id');

    expect(crAvailable($account))->toBe($before);

    $order = Order::findOrFail($orderId);
    blPay($order, 'bank-1');
    blPay($order->fresh(), 'bank-1');

    $grant = CreditGrant::query()->where('source', CreditGrantSource::TOPUP)->sole();

    expect($grant->credits)->toBe(500)
        ->and($grant->expires_at->equalTo($order->fresh()->paid_at->copy()->addMonths(12)))->toBeTrue()
        ->and(crAvailable($account))->toBe($before + 500);
    $this->assertDatabaseHas('event_log', ['event_type' => 'billing.credits_topup_ordered']);
});

it('keeps what was sold when the pack changes later', function () {
    [$owner, $account] = tpActiveOwner();
    $pack = tpPack();
    $order = app(Orders::class)->forTopup($account->subscription, $pack, $owner);

    $pack->update(['credits' => 9999]);
    blPay($order, 'bank-2');

    expect(CreditGrant::query()->where('source', CreditGrantSource::TOPUP)->sole()->credits)->toBe(500)
        ->and($order->fresh()->kind)->toBe(OrderKind::TOPUP);
});

it('repays an overdraft from a top-up first', function () {
    crRates(['ai_messages' => 1]);
    [$owner, $account, [$hotel]] = blAccount();
    blActivate($account, blPlan('starter', credits: 100));
    crDrain($account);
    app(CreditLedger::class)->grant($account->id, CreditGrantSource::TOPUP, 1, now()->addYear(), 'topup:tiny');
    crMeter($hotel, MeterFeature::AI_MESSAGES, 4);   // -3

    blPay(app(Orders::class)->forTopup($account->subscription, tpPack(), $owner), 'bank-3');

    expect(crAvailable($account))->toBe(497);
});

it('refuses a trial or read-only account, non-owners and unpublished packs (US6-4, US6-5)', function () {
    [$owner, $account, [$hotel]] = blAccount();
    $pack = tpPack();

    blCall($owner, 'POST', '/api/subscription/topups', ['topup_pack_id' => $pack->id])
        ->assertStatus(409)
        ->assertJsonPath('body.reason', 'subscription_not_active');

    blActivate($account, blPlan('starter'));
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);

    blCall($admin, 'POST', '/api/subscription/topups', ['topup_pack_id' => $pack->id])->assertForbidden();
    blCall($owner, 'POST', '/api/subscription/topups', ['topup_pack_id' => tpPack(['status' => PlanStatus::DRAFT])->id])->assertStatus(422);
});

it('grants nothing for a voided top-up order', function () {
    [$owner, $account] = tpActiveOwner();
    $order = app(Orders::class)->forTopup($account->subscription, tpPack(), $owner);

    app(Orders::class)->void($order, 'mistake', $owner);

    expect(fn () => blPay($order->fresh(), 'bank-4'))->toThrow(Exception::class)
        ->and(CreditGrant::query()->where('source', CreditGrantSource::TOPUP)->count())->toBe(0);
});

it('counts a paid top-up as revenue in the range it was paid in, and an unpaid one not at all', function () {
    ExchangeRate::create(['currency' => 'EGP', 'usd_per_unit' => '0.02', 'effective_from' => now()->subYear()->toDateString()]);
    [$owner, $account] = tpActiveOwner();
    $revenue = fn () => app(SubscriptionRevenue::class)->forRange($account->fresh(), now()->subDay(), now()->addDay())['amount_minor'];
    $before = $revenue();

    $order = app(Orders::class)->forTopup($account->subscription, tpPack(), $owner);
    expect($revenue())->toBe($before);

    blPay($order, 'bank-5');
    expect($revenue())->toBe($before + 25_000);

    expect(app(SubscriptionRevenue::class)->forRange($account->fresh(), now()->addDays(2), now()->addDays(3))['amount_minor'] ?? 0)
        ->not->toBe(25_000);
});

it('takes back the unspent credits of a voided paid top-up', function () {
    crRates(['ai_messages' => 1]);
    [$owner, $account, [$hotel]] = tpActiveOwner();
    $order = app(Orders::class)->forTopup($account->subscription, tpPack(), $owner);
    blPay($order, 'bank-6');
    $before = crAvailable($account);
    crMeter($hotel, MeterFeature::AI_MESSAGES, 120);   // spends the 100 plan credits, then 20 of the top-up

    app(Orders::class)->void($order->fresh(), 'refunded', $owner);

    $grant = CreditGrant::query()->where('source', CreditGrantSource::TOPUP)->sole();

    expect($grant->remaining)->toBe(0)
        ->and($grant->expired_at)->not->toBeNull()
        ->and(crAvailable($account))->toBe($before - 120 - 480);
});

it('returns the order already waiting for payment when the owner buys the same pack again', function () {
    [$owner] = tpActiveOwner();
    $pack = tpPack();

    $first = blCall($owner, 'POST', '/api/subscription/topups', ['topup_pack_id' => $pack->id])->assertCreated()->json('body.id');
    $second = blCall($owner, 'POST', '/api/subscription/topups', ['topup_pack_id' => $pack->id])->assertOk()->json('body.id');

    expect($second)->toBe($first)
        ->and(Order::query()->where('kind', OrderKind::TOPUP)->count())->toBe(1);
});

it('sells a top-up while the account is in grace (spec 036, clarification)', function () {
    Notification::fake();
    [$owner, $account] = pyActive();
    $renewal = pyGrace($account);
    expect($account->subscription()->first()->state)->toBe(SubscriptionState::GRACE);

    blCall($owner, 'POST', '/api/subscription/topups', ['topup_pack_id' => tpPack()->id])
        ->assertCreated()
        ->assertJsonPath('body.due_at', null);
});
