<?php

use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\ExchangeRate;
use App\Services\Billing\SubscriptionRevenue;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034, FR-029: revenue for margin. Unpaid choices do not count, a missing
| rate is unknown rather than zero, and currencies are never added together.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function srRange(): array
{
    return [now()->startOfDay(), now()->addDays(10)->endOfDay()];
}

it('does not count an unpaid plan choice as revenue', function () {
    [, $account] = blAccount();
    ExchangeRate::create(['currency' => 'EGP', 'usd_per_unit' => '0.02', 'effective_from' => now()->subYear()->toDateString()]);
    app(Subscriptions::class)->choose($account->subscription, blPlan('starter'), null);

    $revenue = app(SubscriptionRevenue::class)->forRange($account, ...srRange());

    expect($revenue['usd'])->toBeNull()
        ->and($revenue['amount_minor'])->toBeNull()
        ->and($revenue['reason'])->toContain('No order');
});

it('reports a missing exchange rate as unknown, never as zero revenue', function () {
    [, $account] = blAccount();
    blActivate($account, blPlan('starter'));

    $revenue = app(SubscriptionRevenue::class)->forRange($account, ...srRange());

    expect($revenue['amount_minor'])->toBeNull()
        ->and($revenue['currency'])->toBeNull()
        ->and($revenue['reason'])->toBe('No exchange rate for EGP.');
});

it('keeps amounts in different currencies apart and converts each with its own minor units', function () {
    [, $account] = blAccount();
    ExchangeRate::create(['currency' => 'EGP', 'usd_per_unit' => '0.02', 'effective_from' => now()->subYear()->toDateString()]);
    ExchangeRate::create(['currency' => 'KWD', 'usd_per_unit' => '3.25', 'effective_from' => now()->subYear()->toDateString()]);

    $subscription = blActivate($account, blPlan('egp', [100_000, 1, 1]));
    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    app(Subscriptions::class)->cancel($subscription);
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
    blActivate($account, blPlan('kwd', [10_000, 1, 1], currency: 'KWD'));

    $revenue = app(SubscriptionRevenue::class)->forRange($account, now()->subMonths(2), now()->addMonth());

    // 1,000 EGP × 0.02 + 10.000 KWD × 3.25, each apportioned by its overlap.
    expect($revenue['amount_minor'])->toBeNull()
        ->and($revenue['currency'])->toBeNull()
        ->and($revenue['usd'])->toBeGreaterThan(0)
        ->and($revenue['usd'])->toBeLessThanOrEqual(20.0 + 32.5);
});
