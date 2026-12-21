<?php

use App\Models\Order;
use App\Services\Billing\Subscriptions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
| Spec 045, Q17: the migration runs unattended on every deploy, on databases
| that hold data. It converts plans, terms and order lines in place and never
| stops because of what it finds; order amounts do not change.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function pbMigration(): Migration
{
    return require database_path('migrations/2026_12_21_000001_reshape_plans_as_bundles.php');
}

it('converts plans, terms and order lines of the old shape without changing an amount (Q17)', function () {
    $starter = blPlan('starter', 150_000, maxRooms: 40);
    $growth = blPlan('growth', 450_000);

    // An active account with a paid first order, and a hotel_added order made the old way.
    [, $active] = blAccount([12]);
    $subscription = blActivate($active, $starter);
    $legacy = blLegacyHotelAddedOrder($subscription);
    $renewal = $subscription->currentPeriod->order;

    // A trial with a pending choice, and one with nothing pending.
    [$owner, $choosing] = blAccount([5]);
    app(Subscriptions::class)->choose($choosing->subscription, $growth, $owner);
    [, $plain] = blAccount([3]);

    $migration = pbMigration();
    $migration->down();

    expect(Schema::hasColumn('plan_versions', 'bands'))->toBeTrue()
        ->and(Schema::hasColumn('plan_versions', 'price_minor'))->toBeFalse()
        ->and(Schema::hasColumn('order_lines', 'hotel_name'))->toBeTrue()
        ->and(Schema::hasColumn('order_lines', 'plan_name'))->toBeFalse();

    // What a database of the old shape holds: three bands, the room limit on the account, terms
    // without the spec 044 keys, and an order of two hotels.
    $bands = json_encode([
        ['min_rooms' => 0, 'max_rooms' => 30, 'fee_minor' => 120_000],
        ['min_rooms' => 31, 'max_rooms' => 100, 'fee_minor' => 250_000],
        ['min_rooms' => 101, 'max_rooms' => null, 'fee_minor' => 350_000],
    ]);
    DB::table('plan_versions')->update(['bands' => $bands]);
    DB::table('subscriptions')->where('id', $subscription->id)->update([
        'terms' => DB::raw("(terms - 'max_hotels' - 'ai_features' - 'max_rooms') || '{\"bands\": {$bands}}'::jsonb"),
    ]);
    DB::table('subscriptions')->where('id', $choosing->subscription->id)->update([
        'pending_terms' => DB::raw("pending_terms || '{\"bands\": {$bands}}'::jsonb"),
    ]);
    DB::table('subscription_periods')->where('subscription_id', $subscription->id)->update([
        'terms' => DB::raw("(terms - 'max_hotels') || '{\"bands\": {$bands}}'::jsonb"),
    ]);
    DB::table('order_lines')->where('order_id', $renewal->id)->update(['hotel_name' => 'Nile', 'room_count' => 12, 'band_max_rooms' => 30]);
    DB::table('order_lines')->insert([
        'id' => (string) Str::uuid7(), 'order_id' => $renewal->id, 'hotel_name' => 'Sea', 'room_count' => 45,
        'band_min_rooms' => 31, 'band_max_rooms' => 100, 'fee_minor' => 250_000, 'proration_numerator' => 1,
        'proration_denominator' => 1, 'net_minor' => 250_000, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $before = [
        'orders' => DB::table('orders')->orderBy('id')->get(['id', 'net_minor', 'vat_minor', 'total_minor', 'paid_at'])->all(),
        'lines' => DB::table('order_lines')->orderBy('id')->get(['id', 'order_id', 'fee_minor', 'net_minor'])->all(),
    ];

    $migration->up();

    // Plans: the price of the first band, the limit renamed.
    expect(DB::table('plan_versions')->pluck('price_minor')->unique()->all())->toBe([120_000])
        ->and(Schema::hasColumn('plan_versions', 'bands'))->toBeFalse()
        ->and(Schema::hasColumn('plan_versions', 'max_rooms_per_hotel'))->toBeTrue();

    // Terms: price, plan name and the renamed limit; nothing left of the bands.
    $terms = json_decode(DB::table('subscriptions')->where('id', $subscription->id)->value('terms'), true);
    expect($terms)->toMatchArray(['price_minor' => 120_000, 'plan_name' => 'Starter', 'plan_code' => 'starter'])
        ->and($terms)->toHaveKey('max_rooms_per_hotel')->and($terms['max_rooms_per_hotel'])->toBeNull()
        ->and($terms)->not->toHaveKeys(['bands', 'max_rooms']);

    $pending = json_decode(DB::table('subscriptions')->where('id', $choosing->subscription->id)->value('pending_terms'), true);
    expect($pending)->toMatchArray(['price_minor' => 120_000, 'plan_name' => 'Growth'])->and($pending)->not->toHaveKey('bands');

    $period = json_decode(DB::table('subscription_periods')->where('subscription_id', $subscription->id)->value('terms'), true);
    expect($period)->toMatchArray(['price_minor' => 120_000, 'plan_name' => 'Starter'])->and($period)->not->toHaveKey('bands');

    // A trial with no terms and no pending choice is left as it was.
    expect(DB::table('subscriptions')->where('id', $plain->subscription->id)->first())
        ->terms->toBeNull()->pending_terms->toBeNull();

    // Orders: every amount as it was; lines found their plan through the period, the pending choice or the subscription.
    $after = [
        'orders' => DB::table('orders')->orderBy('id')->get(['id', 'net_minor', 'vat_minor', 'total_minor', 'paid_at'])->all(),
        'lines' => DB::table('order_lines')->orderBy('id')->get(['id', 'order_id', 'fee_minor', 'net_minor'])->all(),
    ];
    expect($after)->toEqual($before)
        ->and(Schema::hasColumn('order_lines', 'hotel_name'))->toBeFalse()
        ->and(Schema::hasColumn('order_lines', 'band_min_rooms'))->toBeFalse();

    $named = fn (string $orderId) => DB::table('order_lines')->where('order_id', $orderId)->get(['plan_name', 'plan_version', 'from_plan_name', 'net_minor']);
    expect($named($renewal->id)->pluck('plan_name')->unique()->all())->toBe(['Starter'])
        ->and($named($renewal->id)->pluck('net_minor')->sort()->values()->all())->toBe([150_000, 250_000])
        ->and($named($renewal->id)->pluck('plan_version')->unique()->all())->toBe([1])
        ->and($named($choosing->subscription->fresh()->pending_order_id)->pluck('plan_name')->all())->toBe(['Growth'])
        ->and($named($legacy->id)->pluck('plan_name')->all())->toBe(['Starter']);

    // The old order is still payable.
    $paid = blPay(Order::findOrFail($legacy->id), 'bank-legacy');
    expect($paid->paid_at)->not->toBeNull();
});

it('runs on a database with no data, and back again', function () {
    $migration = pbMigration();

    $migration->down();
    $migration->up();

    expect(Schema::hasColumn('plan_versions', 'price_minor'))->toBeTrue()
        ->and(Schema::hasColumn('order_lines', 'plan_name'))->toBeTrue();
});
