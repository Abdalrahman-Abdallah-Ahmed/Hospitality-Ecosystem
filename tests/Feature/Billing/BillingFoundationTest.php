<?php

use App\Enums\MeterFeature;
use App\Enums\OrderKind;
use App\Enums\SubscriptionState;
use App\Exceptions\DomainRuleException;
use App\Models\HotelGroup;
use App\Models\Order;
use App\Models\PlanVersion;
use App\Models\Room;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Support\Billing\BillingPeriods;
use App\Support\Billing\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034 foundation: band rules, frozen records, money and period arithmetic,
| one subscription per account, and rooms as a seat.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('accepts bands that cover every room count once', function () {
    PlanVersion::assertValidBands([
        ['min_rooms' => 0, 'max_rooms' => 30, 'fee_minor' => 1],
        ['min_rooms' => 31, 'max_rooms' => null, 'fee_minor' => 2],
    ]);

    expect(PlanVersion::bandFor([
        ['min_rooms' => 0, 'max_rooms' => 30, 'fee_minor' => 1],
        ['min_rooms' => 31, 'max_rooms' => null, 'fee_minor' => 2],
    ], 30)['fee_minor'])->toBe(1);
});

it('refuses bands with a gap, an overlap, a closed end or a negative fee', function (array $bands) {
    expect(fn () => PlanVersion::assertValidBands($bands))->toThrow(DomainRuleException::class);
})->with([
    'gap' => [[['min_rooms' => 0, 'max_rooms' => 10, 'fee_minor' => 1], ['min_rooms' => 12, 'max_rooms' => null, 'fee_minor' => 1]]],
    'overlap' => [[['min_rooms' => 0, 'max_rooms' => 10, 'fee_minor' => 1], ['min_rooms' => 10, 'max_rooms' => null, 'fee_minor' => 1]]],
    'closed end' => [[['min_rooms' => 0, 'max_rooms' => 10, 'fee_minor' => 1]]],
    'not from zero' => [[['min_rooms' => 1, 'max_rooms' => null, 'fee_minor' => 1]]],
    'negative fee' => [[['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => -1]]],
    'empty' => [[]],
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
