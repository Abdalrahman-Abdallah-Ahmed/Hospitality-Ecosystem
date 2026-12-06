<?php

namespace App\Jobs\Billing;

use App\Enums\BillingNoticeKind;
use App\Enums\QueueLane;
use App\Enums\SubscriptionState;
use App\Models\Subscription;
use App\Services\Billing\BillingStanding;
use App\Support\Billing\Reminders;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Moves billing standing along in time (spec 036, R6), every 15 minutes:
 * overdue orders start grace; reminders before grace ends; grace ends in a
 * billing suspension if still unpaid; a reminder before the suspension ends;
 * then the subscription expires.
 *
 * Account-level work, outside any hotel's tenant context. Idempotent: state
 * filters and notice keys make a second run for the same moment a no-op.
 */
class EnforceBillingStandingJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(BillingStanding $standing): void
    {
        $now = now();

        // By id: each step moves rows out of its own filter.
        Subscription::query()
            ->where('state', SubscriptionState::ACTIVE)
            ->whereHas('orders', fn ($orders) => $orders->overdue($now))
            ->lazyById()
            ->each(function (Subscription $subscription) use ($standing) {
                if ($oldest = $subscription->oldestOverdueOrder()) {
                    $standing->enterGrace($subscription, $oldest, 'overdue');
                }
            });

        $this->remind($standing, SubscriptionState::GRACE, 'grace_ends_at', config('billing.grace_reminder_days'), 'grace', BillingNoticeKind::GRACE_REMINDER, $now);

        Subscription::query()
            ->where('state', SubscriptionState::GRACE)
            ->where('grace_ends_at', '<=', $now)
            ->lazyById()
            ->each(fn (Subscription $subscription) => $standing->suspend($subscription));

        $this->remind($standing, SubscriptionState::BILLING_SUSPENDED, 'billing_suspension_ends_at', config('billing.suspension_expiry_reminder_days'), 'expiry', BillingNoticeKind::EXPIRY_REMINDER, $now);

        Subscription::query()
            ->where('state', SubscriptionState::BILLING_SUSPENDED)
            ->where('billing_suspension_ends_at', '<=', $now)
            ->lazyById()
            ->each(fn (Subscription $subscription) => $standing->expireSuspended($subscription));
    }

    /**
     * The closest reminder that is due, once: an account first seen 20 hours
     * before the end gets the 1-day reminder only, and the 7-day one is
     * marked as passed.
     *
     * @param  list<int>  $days
     */
    private function remind(BillingStanding $standing, SubscriptionState $state, string $column, array $days, string $prefix, BillingNoticeKind $kind, CarbonInterface $now): void
    {
        if ($days === []) {
            return;
        }

        Reminders::within(Subscription::query()->where('state', $state), $column, $days, $now)
            ->lazyById()
            ->each(function (Subscription $subscription) use ($standing, $state, $column, $days, $prefix, $kind, $now) {
                [, $keys] = Reminders::due($days, $subscription->{$column}, $now, $prefix);

                $standing->remindOnce($subscription, $kind, $keys, $state);
            });
    }
}
