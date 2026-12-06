<?php

namespace App\Listeners\Billing;

use App\Events\Billing\OrderVoided;
use App\Events\Billing\SubscriptionResumed;
use App\Models\Subscription;
use App\Services\Billing\BillingStanding;

/**
 * Keeps billing standing in step with order and subscription changes made
 * below it (spec 036), without Orders or Subscriptions depending on
 * BillingStanding (which depends on them). Synchronous, inside the caller's
 * transaction, so the change is visible in the same request (FR-020).
 */
class SettleBillingStanding
{
    public function __construct(private readonly BillingStanding $standing) {}

    /** Voiding the last overdue order lifts grace or billing suspension. */
    public function handleOrderVoided(OrderVoided $event): void
    {
        $this->standing->settle(Subscription::query()->findOrFail($event->order->subscription_id), 'void');
    }

    /** An order that fell overdue while cancelled starts grace at the resume, with its full length. */
    public function handleSubscriptionResumed(SubscriptionResumed $event): void
    {
        if ($oldest = $event->subscription->oldestOverdueOrder()) {
            $this->standing->enterGrace($event->subscription, $oldest, 'resumed', now());
        }
    }
}
