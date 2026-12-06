<?php

use App\Enums\UserRole;
use App\Jobs\Billing\AdvanceSubscriptionsJob;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Notifications\MonthlyStatementNotification;
use App\Services\Billing\CreditStatement;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037, N16: the owner's statement for each billing period that closes,
| by email only, once per period.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

function msRun(): void
{
    (new AdvanceSubscriptionsJob)->handle(app(Subscriptions::class));
}

it('emails the owner one statement for the period that closed', function () {
    [$owner, $account, [$hotel]] = blAccount();
    $admin = User::factory()->role(UserRole::ADMIN)->create(['hotel_id' => $hotel->id]);
    $subscription = blActivate($account, blPlan('starter'));
    $closed = $subscription->currentPeriod;

    $this->travelTo($closed->ends_at->copy()->addMinute());
    msRun();
    msRun();

    Notification::assertSentToTimes($owner, MonthlyStatementNotification::class, 1);
    Notification::assertSentTo($owner, MonthlyStatementNotification::class, function (MonthlyStatementNotification $n, array $channels) use ($closed) {
        return $channels === ['mail']
            && $n->statement['from'] === $closed->starts_at->toDateString()
            && $n->statement['payments'] === 1
            && $n->statement['credits_used'] === 0;
    });
    Notification::assertNotSentTo($admin, MonthlyStatementNotification::class);
});

it('can be switched off by the owner', function () {
    [$owner, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));
    NotificationPreference::create(['user_id' => $owner->id, 'kind' => 'billing.statement', 'email' => false]);

    $this->travelTo($subscription->currentPeriod->ends_at->copy()->addMinute());
    msRun();

    // Email is its only channel, so nothing is sent.
    Notification::assertNotSentTo($owner, MonthlyStatementNotification::class);
});

it('still renews the subscription when the statement cannot be built', function () {
    [$owner, $account] = blAccount();
    $subscription = blActivate($account, blPlan('starter'));
    $closed = $subscription->currentPeriod;
    $this->mock(CreditStatement::class, fn ($mock) => $mock->shouldReceive('usage')->andThrow(new RuntimeException('statement query failed')));

    $this->travelTo($closed->ends_at->copy()->addMinute());
    msRun();

    expect($subscription->fresh()->currentPeriod->starts_at->equalTo($closed->ends_at))->toBeTrue();
    Notification::assertNotSentTo($owner, MonthlyStatementNotification::class);
});
