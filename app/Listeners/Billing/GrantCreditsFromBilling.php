<?php

namespace App\Listeners\Billing;

use App\Enums\CreditGrantSource;
use App\Events\Billing\SubscriptionPeriodStarted;
use App\Events\Billing\SubscriptionUpgraded;
use App\Events\Billing\TrialStarted;
use App\Models\CreditGrant;
use App\Services\Billing\CreditLedger;

/**
 * Turns spec 034's credit figures into ledger grants (spec 035, R13).
 *
 * Synchronous, inside the subscription transaction that dispatched the event,
 * so a period never exists without its grant. Each grant has a key of its
 * source, so a replayed event grants nothing more (FR-004). Discovered by
 * Laravel's event discovery through the handle* method types.
 */
class GrantCreditsFromBilling
{
    public function __construct(private readonly CreditLedger $ledger) {}

    public function handleTrialStarted(TrialStarted $event): void
    {
        $subscription = $event->subscription;

        $this->ledger->grant(
            $subscription->hotel_group_id,
            CreditGrantSource::TRIAL,
            $event->credits(),
            $subscription->trial_ends_at,
            'trial:'.$subscription->id,
            origin: $subscription,
        );
    }

    public function handleSubscriptionPeriodStarted(SubscriptionPeriodStarted $event): void
    {
        $subscription = $event->subscription;

        $this->ledger->grant(
            $subscription->hotel_group_id,
            CreditGrantSource::PLAN_PERIOD,
            $event->period->included_credits,
            $event->period->ends_at,
            'period:'.$event->period->id,
            origin: $event->period,
            at: $event->period->starts_at,
        );

        // The trial ends when the plan starts, even before day 14
        // (clarification 2026-12-02): its credits expire then. After the
        // grant, so the account is never seen at 0 in between.
        if ($event->activation && $trial = CreditGrant::query()->where('idempotency_key', 'trial:'.$subscription->id)->first()) {
            $this->ledger->expire($trial, $event->period->starts_at, 'trial_converted');
        }
    }

    public function handleSubscriptionUpgraded(SubscriptionUpgraded $event): void
    {
        $this->ledger->grant(
            $event->subscription->hotel_group_id,
            CreditGrantSource::UPGRADE,
            $event->credits,
            $event->creditsExpireAt,
            'upgrade:'.$event->order->id,
            origin: $event->order,
        );
    }
}
