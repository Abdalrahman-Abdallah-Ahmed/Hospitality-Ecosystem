<?php

namespace App\Services\Billing;

use App\Enums\BillingNoticeKind;
use App\Enums\SubscriptionState;
use App\Events\Billing\SubscriptionExpired;
use App\Events\Billing\SubscriptionPeriodStarted;
use App\Events\Billing\SubscriptionResumed;
use App\Events\Billing\TrialStarted;
use App\Exceptions\BillingRuleException;
use App\Exceptions\DomainRuleException;
use App\Models\CreditGrant;
use App\Models\HotelGroup;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\User;
use App\Notifications\BillingStandingNotification;
use App\Services\Notifications\StaffNotices;
use App\Support\Audit\EventLogger;
use App\Support\Billing\BillingPeriods;
use App\Support\Localization\Locale;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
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

        // A trial carries the Free plan's limits, so it never ends over them
        // (spec 044, FR-015); without a Free plan, today's hotel limit only.
        $free = $this->catalogue->freeFallback();

        $subscription = new Subscription;
        $subscription->forceFill([
            'hotel_group_id' => $account->id,
            'state' => SubscriptionState::TRIAL,
            'trial_ends_at' => now()->addDays((int) config('billing.trial_days')),
            'trial_credit_allowance' => (int) config('billing.trial_credit_allowance'),
            'trial_hotel_limit' => $free?->max_hotels ?? (int) config('billing.trial_hotel_limit'),
            'trial_room_limit' => $free?->max_rooms_per_hotel,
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
        // Never a plan whose hotel or room limits the account is over (spec 044, FR-015a).
        app(PlanLimits::class)->assertFits($subscription->account, $version);

        return $this->locked($subscription, function (Subscription $subscription) use ($version, $by) {
            $pending = $subscription->pendingOrder()->first();

            if ($pending && $pending->paid_at === null && ! $pending->isVoided()) {
                $this->orders->void($pending, __('Replaced by another plan choice.', locale: Locale::forAccount($subscription->account)), $by);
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
        // A pending choice was checked when it was made; payment never fails on limits.
        if ($version) {
            app(PlanLimits::class)->assertFits($subscription->account, $version);
        }

        return $this->locked($subscription, function (Subscription $subscription) use ($at, $version, $withoutPayment) {
            // Leaving Free (spec 044, FR-016): what is left of its month's credits goes.
            $freePeriodId = $subscription->state === SubscriptionState::FREE ? $subscription->current_period_id : null;

            if ($freePeriodId) {
                SubscriptionPeriod::query()->whereKey($freePeriodId)->where('ends_at', '>', $at)->update(['ends_at' => $at]);
            }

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
                'migrate_to_plan_version_id' => null,
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
                'expired_at' => null,
            ])->save();

            $period = $this->startPeriod($subscription, $at, BillingPeriods::endOf($at, 0), $orderId);

            $this->audit($subscription, $withoutPayment ? 'activated_without_payment' : 'activated', array_filter([
                'period_id' => $period->id,
                'from' => $freePeriodId ? SubscriptionState::FREE->value : null,
            ]));
            SubscriptionPeriodStarted::dispatch($subscription, $period, true);

            if ($freePeriodId && $grant = CreditGrant::query()->where('idempotency_key', "period:{$freePeriodId}")->first()) {
                app(CreditLedger::class)->expire($grant, $at, 'plan_started');
            }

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
     * An unpaid trial, or a cancelled subscription at its period end, moves to
     * the Free plan instead of becoming read-only (spec 044, FR-005, FR-006).
     * Those two automatic moves fall back to expire() when no Free plan is
     * published, when the account is over the Free plan's limits (FR-015a) or
     * when it still owes an order (FR-007). An unpaid plan choice is kept:
     * paying it still starts that plan.
     *
     * Everything is decided on the locked row, so a subscription resumed or
     * paid meanwhile is left alone, and a second call changes nothing.
     *
     * @param  'trial_ended'|'cancellation_ended'|'owner_downgrade'|'super_admin'  $cause  a
     *                                                                                     cancellation that chose Free is recorded as `owner_downgrade`
     */
    public function moveToFree(Subscription $subscription, string $cause): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($cause) {
            $movable = match ($subscription->state) {
                SubscriptionState::TRIAL, SubscriptionState::EXPIRED => true,
                SubscriptionState::CANCELLED => $cause === 'cancellation_ended',
                default => false,
            };

            if (! $movable) {
                return $subscription;
            }

            $automatic = in_array($cause, ['trial_ended', 'cancellation_ended'], true);
            $version = $this->catalogue->freeFallback();

            // A deleted account keeps its subscription row: it ends, and never goes to Free.
            $deleted = $subscription->account === null;
            $breach = $automatic && $version ? $this->breachOf($subscription, $version) : null;
            $owes = $automatic && $subscription->overdueTotals() !== [];

            if ($automatic && (! $version || $deleted || $breach || $owes)) {
                $expired = $this->expire($subscription);

                // A cancelled account over the Free plan's limits is told why it is read-only
                // (spec 045, FR-012b); one that owes an order is told about that, not limits.
                if ($breach && ! $owes && $cause === 'cancellation_ended') {
                    BillingStandingNotification::toAccount($subscription->hotel_group_id, BillingNoticeKind::FREE_NOT_FITTING, ['plan' => $version->plan->name, ...$breach]);
                }

                return $expired;
            }

            if (! $version) {
                return $subscription;
            }

            if ($cause === 'cancellation_ended' && $subscription->scheduledPlanVersion?->plan_id === $version->plan_id) {
                $cause = 'owner_downgrade';
            }

            $terms = $this->catalogue->snapshot($version);
            $now = now();
            $subscription->forceFill([
                'state' => SubscriptionState::FREE,
                'plan_version_id' => $version->id,
                'terms' => $terms,
                'has_custom_terms' => false,
                'period_anchor_at' => $now,
                'cancel_at_period_end' => false,
                'cancelled_at' => null,
                'scheduled_plan_version_id' => null,
                'migrate_to_plan_version_id' => null,
                'expired_at' => null,
            ])->save();

            $period = $this->startPeriod($subscription, $now, BillingPeriods::endOf($now, 0));

            $this->audit($subscription, 'moved_to_free', ['cause' => $cause, 'plan_version_id' => $version->id, 'period_id' => $period->id]);
            SubscriptionPeriodStarted::dispatch($subscription, $period, true);

            BillingStandingNotification::toAccount($subscription->hotel_group_id, BillingNoticeKind::MOVED_TO_FREE, [
                'state' => SubscriptionState::FREE->value,
                ...array_intersect_key($terms, array_flip(['included_credits', 'ai_features', 'max_hotels', 'max_rooms_per_hotel'])),
            ]);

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

    /**
     * Put an account on the Free plan $version (spec 044), refusing one over
     * its limits (FR-015a): at once when no paid period is running (trial,
     * expired), at the end of the paid period otherwise.
     */
    public function switchToFree(Subscription $subscription, PlanVersion $version, string $cause): Subscription
    {
        app(PlanLimits::class)->assertFits($subscription->account, $version);

        return $subscription->state->awaitsFirstPayment()
            ? $this->moveToFree($subscription, $cause)
            : $this->downgradeToFree($subscription, $version);
    }

    /**
     * Choose the Free plan from a paid one (spec 044, FR-017): a cancellation
     * at the period end that remembers the choice, so the move is recorded as
     * the owner's downgrade. Grace refuses it, as it refuses cancel().
     */
    public function downgradeToFree(Subscription $subscription, PlanVersion $free): Subscription
    {
        return DB::transaction(function () use ($subscription, $free) {
            $this->cancel($subscription);

            return $this->locked($subscription, function (Subscription $subscription) use ($free) {
                $subscription->forceFill(['scheduled_plan_version_id' => $free->id])->save();
                $this->audit($subscription, 'change_scheduled', ['plan_version_id' => $free->id]);

                return $subscription;
            });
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
                // A downgrade to Free is a cancellation; resuming drops it (spec 044).
                'scheduled_plan_version_id' => null,
            ])->save();

            $this->audit($subscription, 'resumed');

            // Spec 036: an order that fell overdue while cancelled starts grace now.
            SubscriptionResumed::dispatch($subscription);

            return $subscription;
        });
    }

    public function extendTrial(Subscription $subscription, CarbonInterface $endsAt, string $reason): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($endsAt, $reason) {
            if ($subscription->state !== SubscriptionState::TRIAL) {
                throw new DomainRuleException(__('billing.not_trial'), 422);
            }

            if ($endsAt->lte(now()) || $endsAt->lte($subscription->trial_ends_at)) {
                throw new DomainRuleException(__('The new trial end must be later than now and than the current end.'), 422);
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

    /** A trial's room limit (spec 044); null lifts it. */
    public function setTrialRoomLimit(Subscription $subscription, ?int $limit, string $reason): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($limit, $reason) {
            $from = $subscription->trial_room_limit;
            $subscription->forceFill(['trial_room_limit' => $limit])->save();
            $this->audit($subscription, 'trial_room_limit_changed', ['from' => $from, 'to' => $limit, 'reason' => $reason]);

            return $subscription;
        });
    }

    /**
     * Custom terms for one account (US7-4). They apply to every order made from
     * now on; orders already made keep their amounts.
     *
     * @param  array{price_minor?: int, included_credits?: int, max_hotels?: int|null, max_rooms_per_hotel?: int|null}  $custom  a key left out keeps the plan's value, a null limit is unlimited
     */
    public function setCustomTerms(Subscription $subscription, array $custom, string $reason): Subscription
    {
        return $this->locked($subscription, function (Subscription $subscription) use ($custom, $reason) {
            $version = $subscription->planVersion ?? throw new DomainRuleException(__('Assign a plan before setting custom terms.'), 422);

            // A Free account never gets an order, so a price there would never be charged (R10).
            if ($subscription->state === SubscriptionState::FREE && ($custom['price_minor'] ?? 0) > 0) {
                throw new DomainRuleException(__('billing.custom_price_on_free'), 422);
            }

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

    /**
     * Apply what is waiting for a new period: a super admin's migration first, then
     * the owner's scheduled change. Each is checked against the account's hotels
     * and rooms at this moment (spec 045, R7): one the account has outgrown is
     * cleared and recorded, and the period starts on the terms it has. A migration
     * is skipped without a notice, because the owner never asked for it; a
     * scheduled change is dropped and the owner told. A migration that applies
     * clears the scheduled change, as before.
     */
    private function applyPendingVersion(Subscription $subscription): void
    {
        $version = $this->waitingVersion($subscription, $subscription->migrate_to_plan_version_id, 'migration_skipped')
            ?? $this->waitingVersion($subscription, $subscription->scheduled_plan_version_id, 'scheduled_change_dropped', BillingNoticeKind::CHANGE_DROPPED);

        $subscription->forceFill([
            'migrate_to_plan_version_id' => null,
            'scheduled_plan_version_id' => null,
            ...($version ? [
                'plan_version_id' => $version->id,
                'terms' => $this->catalogue->snapshot($version),
                'has_custom_terms' => false,
            ] : []),
        ])->save();

        if ($version) {
            $this->audit($subscription, 'plan_version_applied', ['plan_version_id' => $version->id]);
        }
    }

    /**
     * The version waiting for this period, or null when there is none or the
     * account has outgrown it. An outgrown one is recorded as $verb and, with
     * $notice, the account is told.
     */
    private function waitingVersion(Subscription $subscription, ?string $versionId, string $verb, ?BillingNoticeKind $notice = null): ?PlanVersion
    {
        if (! $versionId) {
            return null;
        }

        $version = PlanVersion::findOrFail($versionId);

        if (! $breach = $this->breachOf($subscription, $version)) {
            return $version;
        }

        $this->audit($subscription, $verb, [
            'plan_version_id' => $version->id,
            ...Arr::except($breach, 'hotel'),
            'hotel_id' => $breach['hotel']['id'] ?? null,
        ]);

        if ($notice) {
            BillingStandingNotification::toAccount($subscription->hotel_group_id, $notice, ['plan' => $version->plan->name, ...$breach]);
        }

        return null;
    }

    /**
     * The limit of $version the account is over, or null when it fits. A deleted
     * account has no hotels, so nothing to be over: without this, one of them
     * would stop the lifecycle job for every account after it.
     *
     * @return array{limit: string, max: int, current: int, hotel: array{id: string, name: string}|null}|null
     */
    private function breachOf(Subscription $subscription, PlanVersion $version): ?array
    {
        return $subscription->account ? app(PlanLimits::class)->breachOf($subscription->account, $version) : null;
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

        // The Free plan charges nothing: no order, so nothing falls due (spec 044, SC-002).
        if ($subscription->state === SubscriptionState::FREE) {
            return $period;
        }

        $orderId ??= $this->orders->forPeriod($subscription, $period)->id;
        $period->update(['order_id' => $orderId]);

        return $period;
    }
}
