<?php

use App\Enums\SubscriptionState;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| Spec 034, US6: cancel to the end of the paid period, resume before it, and
| expire after it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

it('cancels to the period end and clears a scheduled change (US6-1)', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('big', [200_000, 1, 1]));
    blCall($owner, 'POST', '/api/subscription/plan', ['plan_id' => blPlan('small', [100_000, 1, 1])->plan_id])->assertStatus(202);

    blCall($owner, 'POST', '/api/subscription/cancel')
        ->assertOk()
        ->assertJsonPath('body.state', 'cancelled')
        ->assertJsonPath('body.cancel_at_period_end', true)
        ->assertJsonPath('body.scheduled_change', null);

    blCall($owner, 'POST', '/api/activity-category', ['name' => 'Still works', 'hotel_id' => $owner->hotel_id])->assertCreated();
});

it('resumes before the period ends (US6-2)', function () {
    [$owner, $account] = blAccount();
    blActivate($account, blPlan('a'));
    blCall($owner, 'POST', '/api/subscription/cancel')->assertOk();

    blCall($owner, 'POST', '/api/subscription/resume')->assertOk()->assertJsonPath('body.state', 'active');
});

it('expires a cancelled subscription after its period (US6-3)', function () {
    [$owner, $account] = blAccount();
    $subscription = blActivate($account, blPlan('a'));
    blCall($owner, 'POST', '/api/subscription/cancel')->assertOk();

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));

    expect($subscription->fresh()->state)->toBe(SubscriptionState::EXPIRED);
    blCall($owner, 'POST', '/api/subscription/resume')->assertStatus(402);
});

it('refuses to cancel anything but an active subscription, and to resume after the end', function () {
    [$owner, $account] = blAccount();

    blCall($owner, 'POST', '/api/subscription/cancel')->assertStatus(422);

    $subscription = blActivate($account, blPlan('a'));
    blCall($owner, 'POST', '/api/subscription/cancel')->assertOk();
    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());

    blCall($owner, 'POST', '/api/subscription/resume')->assertStatus(422);
});
