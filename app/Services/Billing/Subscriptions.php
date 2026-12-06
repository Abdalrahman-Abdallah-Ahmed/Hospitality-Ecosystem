<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionState;
use App\Events\Billing\SubscriptionExpired;
use App\Events\Billing\SubscriptionPeriodStarted;
use App\Events\Billing\SubscriptionResumed;
use App\Events\Billing\TrialStarted;
use App\Exceptions\BillingRuleException;
use App\Exceptions\DomainRuleException;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\User;
use App\Services\Notifications\StaffNotices;
use App\Support\Audit\EventLogger;
use App\Support\Billing\BillingPeriods;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The subscription lifecycle (spec 034). Every change runs in a transaction
 * holding the subscription row lock and records one platform event, with
 * whoever is signed in as actor (owner or super admin) or the system.
 */
class Subscriptions
{
    public function __construct(
        private readonly Orders $orders,
        private readonly PlanCatalogue $catalogue,
    ) {}

    /** Every account starts on a trial (R1). Idempotent. */
    public function startTrial(HotelGroup $account): Subscription
    {
        if ($existing = Subscription::query()->where('hotel_group_id', $account->id)->first()) {
            return $existing;
        }

        $subscription = new Subscription;
        $subscription->forceFill([
            'hotel_group_id' => $account->id,
            'state' => SubscriptionState::TRIAL,
            'trial_ends_at' => now()->addDays((int) config('billing.trial_days')),
            'trial_credit_allowance' => (int) config('billing.trial_credit_allowance'),
            'trial_hotel_limit' => (int) config('billing.trial_hotel_limit'),
        ])->save();

        $this->audit($subscription, 'trial_started');
        TrialStarted::dispatch($subscription);

        return $subscription;
    }

    /**
     * A plan chosen from trial or expired: recorded with its first order, and
     * nothing changes until that order is paid (FR-011a). A new choice voids
     * an earlier unpaid one.
     */
    public function choose(Subscription $subscription, PlanVersion $version, ?User $by): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($version, $by) {
            $pending = $subscription->pendingOrder()->first();

            if ($pending && $pending->paid_at === null && ! $pending->isVoided()) {
                $this->orders->void($pending, 'Replaced by another plan choice.', $by);
            }

            $terms = $this->catalogue->snapshot($version);
            $order = $this->orders->forFirstPeriod($subscription, $terms, now(), $by);

            $subscription->forceFill([
                'pending_plan_version_id' => $version->id,
                'pending_terms' => $terms,
                'pending_order_id' => $order->id,
            ])->save();

            $this->audit($subscription, 'plan_chosen', ['plan_version_id' => $version->id, 'order_id' => $order->id]);

            return $subscription;
        });
    }

    /**
     * Start the first paid period, at the moment of payment (or of a super
     * admin's activation without payment). Uses the pending choice unless a
     * version is given.
     */
    public function activate(Subscription $subscription, CarbonInterface $at, ?PlanVersion $version = null, bool $withoutPayment = false): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($at, $version, $withoutPayment) {
            $terms = $version ? $this->catalogue->snapshot($version) : $subscription->pending_terms;
            $versionId = $version?->id ?? $subscription->pending_plan_version_id;
            $orderId = $version ? null : $subscription->pending_order_id;

            $subscription->forceFill([
                'state' => SubscriptionState::ACTIVE,
                'plan_version_id' => $versionId,
                'terms' => $terms,
                'has_custom_terms' => false,
                'period_anchor_at' => $at,
                'pending_plan_version_id' => null,
                'pending_terms' => null,
                'pending_order_id' => null,
                'scheduled_plan_version_id' => null,
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
                'expired_at' => null,
            ])->save();

            $period = $this->startPeriod($subscription, $at, BillingPeriods::endOf($at, 0), $orderId);

            $this->audit($subscription, $withoutPayment ? 'activated_without_payment' : 'activated', ['period_id' => $period->id]);
            SubscriptionPeriodStarted::dispatch($subscription, $period, true);

            return $subscription;
        });
    }

    /** A trial past its end, or a cancelled subscription past its period end (FR-014). */
    public function expire(Subscription $subscription): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) {
            $subscription->forceFill([
                'state' => SubscriptionState::EXPIRED,
                'expired_at' => now(),
                'cancel_at_period_end' => false,
            ])->save();

            $this->audit($subscription, 'expired');
            SubscriptionExpired::dispatch($subscription);

            return $subscription;
        });
    }

    /**
     * Start every period that should have started by $now, in order (catch-up
     * after missed runs). A scheduled change or a version migration applies
     * first. Returns the periods started.
     *
     * @return list<SubscriptionPeriod>
     */
    public function renew(Subscription $subscription, CarbonInterface $now): array
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($now) {
            $started = [];

            // Periods keep renewing in grace; a billing suspension pauses them (spec 036).
            while ($subscription->state->renews() && $subscription->currentPeriod->ends_at->lte($now)) {
                $this->applyPendingVersion($subscription);

                $closed = $subscription->currentPeriod;
                $start = $closed->ends_at;
                $index = BillingPeriods::indexOf($subscription->period_anchor_at, $start);
                $period = $this->startPeriod($subscription, $start, BillingPeriods::endOf($subscription->period_anchor_at, $index));

                $this->audit($subscription, 'renewed', ['period_id' => $period->id]);
                SubscriptionPeriodStarted::dispatch($subscription, $period);
                // The owner's statement for the period that closed (spec 037, N16).
                app(StaffNotices::class)->periodClosed($subscription->hotel_group_id, $closed);
                $started[] = $period;
            }

            return $started;
        });
    }

    /**
     * Start a new period at $at, anchoring the billing schedule there (spec
     * 036, FR-019): a billing suspension paused renewal, so the account picks
     * up from the moment it was restored. The caller holds the row lock.
     */
    public function restartPeriod(Subscription $subscription, CarbonInterface $at): SubscriptionPeriod
    {
        $this->applyPendingVersion($subscription);

        $subscription->forceFill(['period_anchor_at' => $at])->save();
        $period = $this->startPeriod($subscription, $at, BillingPeriods::endOf($at, 0));

        $this->audit($subscription, 'renewed', ['period_id' => $period->id, 'restarted' => true]);
        SubscriptionPeriodStarted::dispatch($subscription, $period);

        return $period;
    }

    public function cancel(Subscription $subscription): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) {
            // In grace the overdue orders come first: a cancelled account's
            // orders start no grace, so cancelling would escape the debt (spec 036).
            if ($subscription->state === SubscriptionState::GRACE) {
                throw new BillingRuleException(__('billing.overdue_orders'), 409, 'overdue_orders', ['overdue' => $subscription->overdueTotals()]);
            }

            if ($subscription->state !== SubscriptionState::ACTIVE) {
                throw new DomainRuleException(__('billing.not_active'), 422);
            }

            $subscription->forceFill([
                'state' => SubscriptionState::CANCELLED,
                'cancel_at_period_end' => true,
                'cancelled_at' => now(),
                'scheduled_plan_version_id' => null,
            ])->save();

            $this->audit($subscription, 'cancelled');

            return $subscription;
        });
    }

    public function resume(Subscription $subscription): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) {
            if ($subscription->state !== SubscriptionState::CANCELLED || $subscription->currentPeriod?->ends_at->lte(now())) {
                throw new DomainRuleException(__('billing.not_cancelled'), 422);
            }

            $subscription->forceFill([
                'state' => SubscriptionState::ACTIVE,
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
            ])->save();

            $this->audit($subscription, 'resumed');

            // Spec 036: an order that fell overdue while cancelled starts grace now.
            SubscriptionResumed::dispatch($subscription);

            return $subscription;
        });
    }

    /**
     * A hotel joined an account mid-period: charge its band, prorated to the
     * period end (FR-023). Accounts with no paid period are not charged.
     */
    public function hotelJoined(Hotel $hotel): void
    {
        $subscription = Subscription::query()->where('hotel_group_id', $hotel->hotel_group_id)->first();

        if ($subscription?->currentPeriod && in_array($subscription->state, [SubscriptionState::ACTIVE, SubscriptionState::GRACE, SubscriptionState::CANCELLED], true)) {
            $this->orders->forHotelAdded($subscription, $hotel, now());
        }
    }

    public function extendTrial(Subscription $subscription, CarbonInterface $endsAt, string $reason): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($endsAt, $reason) {
            if ($subscription->state !== SubscriptionState::TRIAL) {
                throw new DomainRuleException(__('billing.not_trial'), 422);
            }

            if ($endsAt->lte(now()) || $endsAt->lte($subscription->trial_ends_at)) {
                throw new DomainRuleException('The new trial end must be later than now and than the current end.', 422);
            }

            $subscription->forceFill(['trial_ends_at' => $endsAt, 'trial_reminders_sent' => []])->save();
            $this->audit($subscription, 'trial_extended', ['ends_at' => $endsAt->toIso8601String(), 'reason' => $reason]);

            return $subscription;
        });
    }

    public function setTrialHotelLimit(Subscription $subscription, int $limit, string $reason): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($limit, $reason) {
            $from = $subscription->trial_hotel_limit;
            $subscription->forceFill(['trial_hotel_limit' => $limit])->save();
            $this->audit($subscription, 'trial_hotel_limit_changed', ['from' => $from, 'to' => $limit, 'reason' => $reason]);

            return $subscription;
        });
    }

    /**
     * Custom terms for one account (US7-4). They apply to every order made from
     * now on; orders already made keep their amounts.
     *
     * @param  array{bands?: array, included_credits?: int}  $custom
     */
    public function setCustomTerms(Subscription $subscription, array $custom, string $reason): Subscription
    {
        if (isset($custom['bands'])) {
            PlanVersion::assertValidBands($custom['bands']);
        }

        return $this->locked($subscription, function (Subscription $subscription) use ($custom, $reason) {
            $version = $subscription->planVersion ?? throw new DomainRuleException('Assign a plan before setting custom terms.', 422);

            $subscription->forceFill([
                'terms' => $this->catalogue->snapshot($version, $custom),
                'has_custom_terms' => true,
            ])->save();

            $this->audit($subscription, 'custom_terms_set', ['reason' => $reason]);

            return $subscription;
        });
    }

    public function clearCustomTerms(Subscription $subscription, string $reason): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($reason) {
            if ($subscription->planVersion) {
                $subscription->forceFill([
                    'terms' => $this->catalogue->snapshot($subscription->planVersion),
                    'has_custom_terms' => false,
                ])->save();
            }

            $this->audit($subscription, 'custom_terms_cleared', ['reason' => $reason]);

            return $subscription;
        });
    }

    /**
     * Run $callback on a fresh, locked copy of the subscription, inside a
     * transaction, and hand back that copy.
     *
     * @template T
     *
     * @param  callable(Subscription): T  $callback
     * @return T
     */
    public function locked(Subscription $subscription, callable $callback): mixed
    {
        return DB::transaction(fn () => $callback(
            Subscription::query()->lockForUpdate()->findOrFail($subscription->id),
        ));
    }

    /** @param  array<string, scalar|null>  $context */
    public function audit(Subscription $subscription, string $verb, array $context = []): void
    {
        EventLogger::recordPlatform("billing.{$verb}", $subscription, context: $context);
    }

    private function applyPendingVersion(Subscription $subscription): void
    {
        $versionId = $subscription->migrate_to_plan_version_id ?? $subscription->scheduled_plan_version_id;

        if (! $versionId) {
            return;
        }

        $version = PlanVersion::findOrFail($versionId);

        $subscription->forceFill([
            'plan_version_id' => $version->id,
            'terms' => $this->catalogue->snapshot($version),
            'has_custom_terms' => false,
            'scheduled_plan_version_id' => null,
            'migrate_to_plan_version_id' => null,
        ])->save();

        $this->audit($subscription, 'plan_version_applied', ['plan_version_id' => $version->id]);
    }

    private function startPeriod(Subscription $subscription, CarbonInterface $start, CarbonInterface $end, ?string $orderId = null): SubscriptionPeriod
    {
        $period = SubscriptionPeriod::create([
            'subscription_id' => $subscription->id,
            'starts_at' => $start,
            'ends_at' => $end,
            'plan_version_id' => $subscription->plan_version_id,
            'terms' => $subscription->terms,
            'included_credits' => $subscription->terms['included_credits'],
        ]);

        $subscription->forceFill(['current_period_id' => $period->id])->save();
        $subscription->setRelation('currentPeriod', $period);

        $orderId ??= $this->orders->forPeriod($subscription, $period)->id;
        $period->update(['order_id' => $orderId]);

        return $period;
    }
}
