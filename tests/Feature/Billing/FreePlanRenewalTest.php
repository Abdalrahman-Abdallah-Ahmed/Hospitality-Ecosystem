<?php

use App\Enums\SubscriptionState;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Jobs\Billing\EnforceBillingStandingJob;
use App\Models\CreditGrant;
use App\Models\Order;
use App\Models\Subscription;
use App\Notifications\MonthlyStatementNotification;
use App\Services\Billing\BillingStanding;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 044: a Free account renews monthly with fresh credits and never an
| order (FR-008, SC-002), follows its own plan's newest version (SC-005), and
| keeps writing (SC-001).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function fprRun(): void
{
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
}

/** An account that has just moved to Free, and its owner. */
function fprFreeAccount(): array
{
    [$owner, $account, $hotels] = blAccount();
    test()->travelTo($account->subscription->trial_ends_at->copy()->addMinute());
    fprRun();

    return [$owner, $account->subscription->fresh(), $hotels];
}

it('renews a Free month with new credits, a statement and no order (FR-008)', function () {
    blFreePlan(credits: 100);
    [$owner, $subscription] = fprFreeAccount();
    $first = $subscription->currentPeriod;

    $this->travelTo($first->ends_at->copy()->addMinute());
    fprRun();

    $subscription->refresh();
    expect($subscription->state)->toBe(SubscriptionState::FREE)
        ->and($subscription->periods()->count())->toBe(2)
        ->and($subscription->currentPeriod->starts_at->equalTo($first->ends_at))->toBeTrue()
        ->and($subscription->currentPeriod->order_id)->toBeNull()
        ->and(Order::query()->where('subscription_id', $subscription->id)->count())->toBe(0)
        ->and(CreditGrant::query()->where('idempotency_key', 'period:'.$subscription->current_period_id)->value('remaining'))->toBe(100);

    Notification::assertSentTo($owner, MonthlyStatementNotification::class);
});

it('never puts a Free account in grace (SC-002)', function () {
    blFreePlan();
    [, $subscription] = fprFreeAccount();

    $this->travelTo(now()->addMonthsNoOverflow(3)->addDay());
    fprRun();
    (new EnforceBillingStandingJob)->handle(app(BillingStanding::class));

    expect($subscription->fresh()->state)->toBe(SubscriptionState::FREE)
        ->and($subscription->fresh()->periods()->count())->toBe(4);
});

it('moves to a newer version of its own Free plan at the next month (SC-005)', function () {
    $v1 = blFreePlan(credits: 100);
    [, $subscription] = fprFreeAccount();

    $catalogue = app(PlanCatalogue::class);
    $v2 = $catalogue->publishVersion($catalogue->createVersion($v1->plan, ['included_credits' => 80]));

    expect($subscription->fresh()->plan_version_id)->toBe($v1->id);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    fprRun();

    $subscription->refresh();
    expect($subscription->plan_version_id)->toBe($v2->id)
        ->and($subscription->currentPeriod->included_credits)->toBe(80);
});

it('keeps its plan when another plan becomes the Free fallback, or its own is retired', function (string $change) {
    $v1 = blFreePlan(credits: 100);
    [, $subscription] = fprFreeAccount();
    $catalogue = app(PlanCatalogue::class);

    if ($change === 'other fallback') {
        $other = $catalogue->createPlan([
            'code' => 'free-b', 'name' => 'Free B', 'currency' => 'EGP', 'included_credits' => 5,
            'credit_rate_set_id' => $v1->credit_rate_set_id,
            'bands' => [['min_rooms' => 0, 'max_rooms' => null, 'fee_minor' => 0]],
        ]);
        $catalogue->publishVersion($other->versions()->first());
        $catalogue->setFreeFallback($other->refresh(), true);
    } else {
        $catalogue->retire($v1->plan);
    }

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    fprRun();

    expect($subscription->fresh()->plan_version_id)->toBe($v1->id)
        ->and($subscription->fresh()->currentPeriod->included_credits)->toBe(100);
})->with(['other fallback', 'retired']);

it('keeps writing on Free (SC-001)', function () {
    blFreePlan();
    [$owner, , [$hotel]] = fprFreeAccount();

    blCall($owner, 'POST', '/api/room', ['hotel_id' => $hotel->id, 'room_number' => '901', 'room_type_id' => roomTypeIdFor($hotel)])
        ->assertCreated();

    expect(Subscription::query()->readOnly()->count())->toBe(0);
});
