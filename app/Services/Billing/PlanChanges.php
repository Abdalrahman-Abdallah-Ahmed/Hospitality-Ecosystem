<?php

namespace App\Services\Billing;

use App\Events\Billing\SubscriptionUpgraded;
use App\Exceptions\DomainRuleException;
use App\Models\Order;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Models\User;

/**
 * Changing the plan of an active subscription (spec 034, R8; spec 045): a plan
 * with a higher price applies now, with an order for the prorated price
 * difference and the full credit difference; anything else waits for renewal.
 */
class PlanChanges
{
    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly Orders $orders,
        private readonly PlanCatalogue $catalogue,
    ) {}

    /**
     * A super admin may apply a cheaper plan now instead of at renewal
     * ($downgradeNow); the period already charged is not refunded.
     *
     * @return array{0: 'upgraded'|'scheduled'|'switched', 1: Order|null}
     */
    public function change(Subscription $subscription, PlanVersion $version, ?User $by, bool $downgradeNow = false): array
    {
        if ($version->currency !== ($subscription->terms['currency'] ?? null)) {
            throw new DomainRuleException(__('billing.other_currency'), 422);
        }

        // Never a plan whose hotel or room limits the account is over (spec 044, FR-015a).
        app(PlanLimits::class)->assertFits($subscription->account, $version);

        $newTerms = $this->catalogue->snapshot($version);
        if ($newTerms['price_minor'] > $subscription->terms['price_minor']) {
            return ['upgraded', $this->upgrade($subscription, $version, $newTerms, $by)];
        }

        return $downgradeNow
            ? ['switched', $this->switchNow($subscription, $version, $newTerms)]
            : ['scheduled', $this->schedule($subscription, $version)];
    }

    /** @param  array<string, mixed>  $newTerms */
    private function upgrade(Subscription $subscription, PlanVersion $version, array $newTerms, ?User $by): Order
    {
        return $this->subscriptions->locked($subscription, function (Subscription $subscription) use ($version, $newTerms, $by) {
            $at = now();
            $oldTerms = $subscription->terms;
            $order = $this->orders->forUpgrade($subscription, $oldTerms, $newTerms, $at, $by);
            $credits = max(0, $newTerms['included_credits'] - $oldTerms['included_credits']);

            $subscription->forceFill([
                'plan_version_id' => $version->id,
                'terms' => $newTerms,
                'has_custom_terms' => false,
                'scheduled_plan_version_id' => null,
            ])->save();

            $this->subscriptions->audit($subscription, 'upgraded', ['plan_version_id' => $version->id, 'order_id' => $order->id, 'credits' => $credits]);

            SubscriptionUpgraded::dispatch(
                $subscription,
                $order,
                $credits,
                $at->copy()->addMonthsNoOverflow((int) config('billing.upgrade_credit_validity_months')),
            );

            return $order;
        });
    }

    /** @param  array<string, mixed>  $newTerms */
    private function switchNow(Subscription $subscription, PlanVersion $version, array $newTerms): null
    {
        $this->subscriptions->locked($subscription, function (Subscription $subscription) use ($version, $newTerms) {
            $subscription->forceFill([
                'plan_version_id' => $version->id,
                'terms' => $newTerms,
                'has_custom_terms' => false,
                'scheduled_plan_version_id' => null,
            ])->save();
            $this->subscriptions->audit($subscription, 'switched', ['plan_version_id' => $version->id]);
        });

        return null;
    }

    private function schedule(Subscription $subscription, PlanVersion $version): null
    {
        $this->subscriptions->locked($subscription, function (Subscription $subscription) use ($version) {
            $subscription->forceFill(['scheduled_plan_version_id' => $version->id])->save();
            $this->subscriptions->audit($subscription, 'change_scheduled', ['plan_version_id' => $version->id]);
        });

        return null;
    }

    public function cancelScheduled(Subscription $subscription): Subscription
    {
        return $this->subscriptions->locked($subscription, function (Subscription $subscription) {
            if (! $subscription->scheduled_plan_version_id) {
                throw new DomainRuleException(__('billing.nothing_scheduled'), 422);
            }

            $subscription->forceFill(['scheduled_plan_version_id' => null])->save();
            $this->subscriptions->audit($subscription, 'scheduled_change_cancelled');

            return $subscription;
        });
    }
}
