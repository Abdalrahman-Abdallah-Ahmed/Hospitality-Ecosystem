<?php

use App\Enums\OrderKind;
use App\Events\Billing\SubscriptionUpgraded;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\Order;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

/*
| Spec 034, US4: upgrade now with a prorated order and the full credit
| difference (valid 12 months); downgrade at renewal.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function pchHalfway($subscription): void
{
    $period = $subscription->currentPeriod;
    test()->travelTo($period->starts_at->copy()->addSeconds(intdiv($period->starts_at->diffInSeconds($period->ends_at), 2)));
}

it('upgrades now, charging the prorated difference and adding the full credit difference (US4-1, US4-5)', function () {
    Event::fake([SubscriptionUpgraded::class]);
    [$owner, $account] = blAccount([12, 12]);
    $subscription = blActivate($account, blPlan('small', [100_000, 1, 1], credits: 1000));
    $periodEnd = $subscription->currentPeriod->ends_at;
    pchHalfway($subscription);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('big', [200_000, 2, 2], credits: 3000)->plan_id])
        ->assertOk()
        ->assertJsonPath('body.plan.code', 'big')
        ->assertJsonPath('body.order.kind', 'upgrade')
        ->assertJsonPath('body.order.net_minor', 100_000);

    $order = Order::where('kind', OrderKind::UPGRADE)->with('lines')->firstOrFail();
    expect($order->lines->pluck('net_minor')->all())->toBe([50_000, 50_000])
        ->and($subscription->fresh()->currentPeriod->ends_at->equalTo($periodEnd))->toBeTrue();

    Event::assertDispatched(SubscriptionUpgraded::class, fn ($event) => $event->credits === 2000
        && $event->creditsExpireAt->equalTo(now()->addMonthsNoOverflow(12)));
});

// A scheduled change keeps the version chosen; a newer version applies only through migration.
it('schedules a cheaper plan for renewal and changes nothing now (US4-2, US4-4)', function () {
    [$owner, $account] = blAccount();
    $big = blPlan('big', [200_000, 1, 1]);
    $subscription = blActivate($account, $big);
    $small = blPlan('small', [100_000, 1, 1]);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => $small->plan_id])
        ->assertStatus(202)
        ->assertJsonPath('body.plan.code', 'big')
        ->assertJsonPath('body.scheduled_change.plan.code', 'small');

    $newer = app(PlanCatalogue::class)->createVersion($small->plan, ['bands' => [
        ['min_rooms' => 0, 'max_rooms' => 30, 'fee_minor' => 90_000],
        ['min_rooms' => 31, 'max_rooms' => 100, 'fee_minor' => 1],
        ['min_rooms' => 101, 'max_rooms' => null, 'fee_minor' => 1],
    ]]);
    app(PlanCatalogue::class)->publishVersion($newer);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    $subscription->refresh();
    expect($subscription->terms['plan_code'])->toBe('small')
        ->and($subscription->scheduled_plan_version_id)->toBeNull()
        ->and($subscription->currentPeriod->order->net_minor)->toBe(100_000);
});

it('cancels a scheduled change (US4-3)', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('big', [200_000, 1, 1]));
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('small', [100_000, 1, 1])->plan_id])->assertStatus(202);

    blCall($owner, 'DELETE', '/api/subscription/scheduled-change')->assertOk()->assertJsonPath('body.scheduled_change', null);
    blCall($owner, 'DELETE', '/api/subscription/scheduled-change')->assertStatus(422);
});

it('treats an equal fee as a scheduled change', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('a', [100_000, 1, 1]));

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('b', [100_000, 1, 1], credits: 5000)->plan_id])->assertStatus(202);
});

it('prorates each upgrade in a period from its own moment', function () {
    [$owner, $account] = blAccount();
    $subscription = blActivate($account, blPlan('a', [100_000, 1, 1]));
    pchHalfway($subscription);

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('b', [200_000, 1, 1])->plan_id])->assertOk();
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('c', [300_000, 1, 1])->plan_id])->assertOk();

    expect(Order::where('kind', OrderKind::UPGRADE)->pluck('net_minor')->all())->toBe([50_000, 50_000]);
});

it('refuses a plan change on a cancelled subscription', function () {
    [$owner, $account] = blAccount();
    app(Subscriptions::class)->cancel(blActivate($account, blPlan('a')));

    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('b', [500_000, 1, 1])->plan_id])->assertStatus(422);
});
