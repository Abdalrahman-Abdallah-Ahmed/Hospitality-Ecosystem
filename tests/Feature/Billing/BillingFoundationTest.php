<?php

use App\Enums\MeterFeature;
use App\Enums\OrderKind;
use App\Enums\SubscriptionState;
use App\Exceptions\DomainRuleException;
use App\Models\HotelGroup;
use App\Models\Order;
use App\Models\Room;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Services\Billing\PlanCatalogue;
use App\Support\Billing\BillingPeriods;
use App\Support\Billing\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034 foundation: the price and limit rules, frozen records, money and period arithmetic,
| one subscription per account, and rooms as a seat.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('accepts one whole price and limits that are empty or at least 1', function () {
    $version = blPlan('starter', 100_000, maxHotels: 3, maxRooms: 30);

    expect($version->price_minor)->toBe(100_000)
        ->and($version->max_hotels)->toBe(3)
        ->and($version->max_rooms_per_hotel)->toBe(30);
    expect(blPlan('open', 0)->max_rooms_per_hotel)->toBeNull();
});

it('refuses a negative price and a limit below 1', function (array $attributes) {
    $draft = app(PlanCatalogue::class)->createPlan([
        'code' => 'draft', 'name' => 'Draft', 'currency' => 'EGP', 'included_credits' => 1,
        'credit_rate_set_id' => blRates()->id, 'price_minor' => 1,
    ])->versions()->first();

    expect(fn () => app(PlanCatalogue::class)->updateDraftVersion($draft, $attributes))->toThrow(DomainRuleException::class);
})->with([
    'negative price' => [['price_minor' => -1]],
    'zero hotels' => [['max_hotels' => 0]],
    'zero rooms per hotel' => [['max_rooms_per_hotel' => 0]],
]);

it('freezes a published plan version', function () {
    $version = blPlan('starter');

    expect(fn () => $version->update(['included_credits' => 5]))->toThrow(DomainRuleException::class);
});

it('rounds prorations and VAT half up to a whole minor unit', function () {
    expect(Money::prorate(100_000, 1, 3))->toBe(33_333)
        ->and(Money::prorate(100_001, 1, 2))->toBe(50_001)
        ->and(Money::vat(450_000, '0.1400'))->toBe(63_000)
        ->and(Money::vat(5, '0.1400'))->toBe(1);
});

it('anchors monthly periods to the activation day', function () {
    $anchor = CarbonImmutable::parse('2027-01-31 10:00:00');

    expect(BillingPeriods::endOf($anchor, 0)->toDateString())->toBe('2027-02-28')
        ->and(BillingPeriods::endOf($anchor, 1)->toDateString())->toBe('2027-03-31')
        ->and(BillingPeriods::endOf(CarbonImmutable::parse('2027-01-30'), 0)->toDateString())->toBe('2027-02-28')
        ->and(BillingPeriods::indexOf($anchor, BillingPeriods::startOf($anchor, 2)))->toBe(2);
});

it('gives each account exactly one subscription', function () {
    [, $account] = blAccount();

    expect(Subscription::where('hotel_group_id', $account->id)->count())->toBe(1)
        ->and($account->subscription->state)->toBe(SubscriptionState::TRIAL);

    expect(fn () => Subscription::query()->insert([
        'id' => (string) Str::uuid(),
        'hotel_group_id' => $account->id,
        'state' => 'trial',
    ]))->toThrow(QueryException::class);
});

it('freezes an order except for being marked paid', function () {
    [, $account] = blAccount();
    blActivate($account, blPlan('starter'));
    $order = Order::firstOrFail();

    $order->forceFill(['paid_at' => now(), 'payment_reference' => 'x'])->save();

    expect(fn () => $order->update(['net_minor' => 1]))->toThrow(DomainRuleException::class)
        ->and($order->kind)->toBe(OrderKind::FIRST_PERIOD);
});

it('counts rooms as a seat after rooms are added and deleted', function () {
    [, $account, [$hotel]] = blAccount([3]);
    $rooms = fn () => UsageCounter::query()
        ->where('hotel_group_id', $account->id)
        ->where('feature_code', MeterFeature::ROOMS->value)
        ->value('used');

    expect((int) $rooms())->toBe(3);

    Room::withoutGlobalScope('hotel')->where('hotel_id', $hotel->id)->first()->delete();

    expect((int) $rooms())->toBe(2)
        ->and(HotelGroup::find($account->id))->not->toBeNull();
});
