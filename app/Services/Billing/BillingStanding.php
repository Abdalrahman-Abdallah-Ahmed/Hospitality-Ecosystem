<?php

namespace App\Services\Billing;

use App\Enums\BillingNoticeKind;
use App\Enums\SubscriptionState;
use App\Exceptions\BillingRuleException;
use App\Models\Order;
use App\Models\Subscription;
use App\Notifications\BillingStandingNotification;
use App\Support\Billing\AccountRecipients;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The one writer of grace and billing suspension (spec 036, R5).
 *
 *   active ─(overdue order)─► grace ─(grace end, still overdue)─► billing_suspended
 *     │ ▲                                    │                              ▲     │
 *     │ └─────(nothing overdue: paid or voided)──────────────────────────┤     │
 *     └──────────(overdue order, billing.grace_days = 0)─────────────────┘     │
 *                                              expired ◄─(suspension end)─────┘
 *
 * With billing.grace_days at 0 (the default) there is no grace: an account
 * goes read-only as soon as an order falls overdue.
 * Every change runs under Subscriptions::locked(), is a no-op when the state no
 * longer matches, and records one billing.* platform event with its trigger.
 * Never reads or writes the manual suspension columns (FR-021).
 */
class BillingStanding
{
    public function __construct(private readonly Subscriptions $subscriptions) {}

    /**
     * An order of an active subscription is overdue. With no grace configured
     * (billing.grace_days = 0) the account goes read-only at once. Otherwise
     * grace runs from the moment the order fell overdue, or from $from when
     * the account could not enter grace then (a cancelled subscription resumed
     * with an old overdue order gets its full grace from the resume). Later
     * overdue orders neither restart nor extend it.
     */
    public function enterGrace(Subscription $subscription, Order $order, string $trigger, ?CarbonInterface $from = null): Subscription
    {
        return $this->subscriptions->locked($subscription, function (Subscription $subscription) use ($order, $trigger, $from) {
            // Only an active account, and only for an order that is really
            // overdue (not paid or voided meanwhile).
            if ($subscription->state !== SubscriptionState::ACTIVE || ! $subscription->hasOverdueOrders()) {
                return $subscription;
            }

            $graceDays = (int) config('billing.grace_days');

            if ($graceDays <= 0) {
                return $this->startSuspension($subscription, ['order_id' => $order->id, 'trigger' => $trigger]);
            }

            $overdueAt = $from ?? $order->due_at ?? now();
            $endsAt = $overdueAt->copy()->addDays($graceDays);

            $subscription->forceFill([
                'state' => SubscriptionState::GRACE,
                'grace_started_at' => now(),
                'grace_ends_at' => $endsAt,
                'billing_notices_sent' => [],
            ])->save();

            $this->subscriptions->audit($subscription, 'grace_started', [
                'order_id' => $order->id,
                'trigger' => $trigger,
                'grace_ends_at' => $endsAt->toIso8601String(),
            ]);
            $this->notify($subscription, BillingNoticeKind::GRACE_STARTED);

            return $subscription;
        });
    }

    /** Grace ended with an order still overdue: the account becomes read-only. */
    public function suspend(Subscription $subscription): Subscription
    {
        return $this->subscriptions->locked($subscription, function (Subscription $subscription) {
            if ($subscription->state !== SubscriptionState::GRACE || $subscription->grace_ends_at?->gt(now())) {
                return $subscription;
            }

            if (! $subscription->hasOverdueOrders()) {
                return $this->lift($subscription, 'grace_end');
            }

            return $this->startSuspension($subscription, ['trigger' => 'grace_end']);
        });
    }

    /**
     * Make the account read-only for non-payment. The caller holds the lock
     * and has checked an order is still overdue.
     *
     * @param  array<string, mixed>  $context
     */
    private function startSuspension(Subscription $subscription, array $context): Subscription
    {
        $subscription->forceFill([
            'state' => SubscriptionState::BILLING_SUSPENDED,
            'grace_started_at' => null,
            'grace_ends_at' => null,
            'billing_suspended_at' => now(),
            'billing_suspension_ends_at' => now()->addDays((int) config('billing.billing_suspension_days')),
            'billing_notices_sent' => [],
        ])->save();

        $this->subscriptions->audit($subscription, 'billing_suspended', [
            ...$context,
            'ends_at' => $subscription->billing_suspension_ends_at->toIso8601String(),
        ]);
        $this->notify($subscription, BillingNoticeKind::SUSPENDED);

        return $subscription;
    }

    /**
     * Lift grace or billing suspension once nothing is overdue (FR-020). Called
     * inside the transaction of every payment and every void, so service is
     * back in the same request.
     */
    public function settle(Subscription $subscription, string $trigger): Subscription
    {
        // Most payments are of accounts in good standing: no lock needed to see that.
        if (! $this->standingCanLift($subscription->state)) {
            return $subscription;
        }

        return $this->subscriptions->locked($subscription, function (Subscription $subscription) use ($trigger) {
            if (! $this->standingCanLift($subscription->state) || $subscription->hasOverdueOrders()) {
                return $subscription;
            }

            return $this->lift($subscription, $trigger);
        });
    }

    /**
     * Still billing-suspended at the end of the suspension: the subscription
     * ends (FR-019a). Its overdue orders stay due.
     */
    public function expireSuspended(Subscription $subscription): Subscription
    {
        // One transaction: clearing the dates and expiring commit together, or
        // neither does and the job finds the account again on its next run.
        return $this->subscriptions->locked($subscription, function (Subscription $subscription) {
            if ($subscription->state !== SubscriptionState::BILLING_SUSPENDED || $subscription->billing_suspension_ends_at?->gt(now())) {
                return $subscription;
            }

            $this->clearStanding($subscription);
            $this->subscriptions->audit($subscription, 'billing_expired', ['reason' => 'billing']);

            $expired = $this->subscriptions->expire($subscription);
            $this->notify($expired, BillingNoticeKind::EXPIRED);

            return $expired;
        });
    }

    /** A super admin gives an account in grace more time (FR-022). Later only. */
    public function extendGrace(Subscription $subscription, CarbonInterface $endsAt, string $reason): Subscription
    {
        return $this->subscriptions->locked($subscription, function (Subscription $subscription) use ($endsAt, $reason) {
            if ($subscription->state !== SubscriptionState::GRACE) {
                throw new BillingRuleException(__('billing.grace_not_active'), 422, 'grace_not_active');
            }

            if ($endsAt->lte(now()) || $endsAt->lte($subscription->grace_ends_at)) {
                throw new BillingRuleException(__('billing.grace_end_too_early'), 422, 'grace_end_too_early');
            }

            $from = $subscription->grace_ends_at;
            $daysLeft = now()->diffInSeconds($endsAt) / 86400;

            $subscription->forceFill([
                'grace_ends_at' => $endsAt,
                // Reminders for days that are ahead again may go out again.
                'billing_notices_sent' => array_values(array_filter(
                    $subscription->billing_notices_sent ?? [],
                    fn (string $key) => ! str_starts_with($key, 'grace_') || (int) substr($key, 6) > $daysLeft,
                )),
            ])->save();

            $this->subscriptions->audit($subscription, 'grace_extended', [
                'from' => $from?->toIso8601String(),
                'to' => $endsAt->toIso8601String(),
                'reason' => $reason,
            ]);

            return $subscription;
        });
    }

    /**
     * Send a reminder once (the trial-reminder pattern of spec 034): the first
     * key is the reminder being sent; the others are earlier reminders it
     * replaces, recorded as passed so a late first run sends only the closest.
     *
     * @param  list<string>  $keys
     */
    public function remindOnce(Subscription $subscription, BillingNoticeKind $kind, array $keys, SubscriptionState $state): void
    {
        $this->subscriptions->locked($subscription, function (Subscription $subscription) use ($kind, $keys, $state) {
            $sent = $subscription->billing_notices_sent ?? [];

            if ($subscription->state !== $state || in_array($keys[0], $sent, true)) {
                return;
            }

            $subscription->forceFill(['billing_notices_sent' => array_values(array_unique([...$sent, ...$keys]))])->save();
            $this->notify($subscription, $kind);
        });
    }

    private function lift(Subscription $subscription, string $trigger): Subscription
    {
        $wasSuspended = $subscription->state === SubscriptionState::BILLING_SUSPENDED;

        // Active first, so the order of a restarted period gets its due date.
        $subscription->forceFill(['state' => SubscriptionState::ACTIVE])->save();
        $this->clearStanding($subscription);

        if ($wasSuspended && $subscription->currentPeriod && $subscription->currentPeriod->ends_at->lte(now())) {
            $this->subscriptions->restartPeriod($subscription, now());
        }

        $this->subscriptions->audit($subscription, 'billing_restored', ['trigger' => $trigger, 'from' => $wasSuspended ? 'billing_suspended' : 'grace']);
        $this->notify($subscription, BillingNoticeKind::RESTORED, overdue: []);

        return $subscription;
    }

    private function clearStanding(Subscription $subscription): void
    {
        $subscription->forceFill([
            'grace_started_at' => null,
            'grace_ends_at' => null,
            'billing_suspended_at' => null,
            'billing_suspension_ends_at' => null,
            'billing_notices_sent' => null,
        ])->save();
    }

    private function standingCanLift(SubscriptionState $state): bool
    {
        return $state === SubscriptionState::GRACE || $state === SubscriptionState::BILLING_SUSPENDED;
    }

    /**
     * The facts are read now, under the lock; the recipients are looked up and
     * the notice sent after commit, so the row lock is not held for them (the
     * CreditAlerts pattern).
     *
     * @param  list<array{currency: string, total_minor: int, orders: int}>|null  $overdue  when already known
     */
    private function notify(Subscription $subscription, BillingNoticeKind $kind, ?array $overdue = null): void
    {
        $notice = new BillingStandingNotification($kind, $subscription->hotel_group_id, [
            'state' => $subscription->state->value,
            'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
            'billing_suspension_ends_at' => $subscription->billing_suspension_ends_at?->toIso8601String(),
            'overdue' => $overdue ?? $subscription->overdueTotals(),
        ]);
        $accountId = $subscription->hotel_group_id;

        DB::afterCommit(fn () => Notification::send(AccountRecipients::for($accountId), $notice));
    }
}
