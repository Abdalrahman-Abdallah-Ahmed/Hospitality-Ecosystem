<?php

namespace App\Jobs\Billing;

use App\Enums\QueueLane;
use App\Enums\SubscriptionState;
use App\Models\Subscription;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Subscriptions;
use App\Services\Notifications\StaffNotices;
use App\Support\Billing\Reminders;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Moves every subscription along in time (spec 034, R7): trial reminders,
 * the end of trials and cancelled subscriptions (to the Free plan, or
 * read-only when there is none, spec 044), and renewal of active and Free
 * ones, catching up on any run that was missed. Scheduled every 15 minutes.
 *
 * Account-level work, so it runs outside any hotel's tenant context. Every
 * step is idempotent: running it twice for the same moment changes nothing
 * the second time.
 */
class AdvanceSubscriptionsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(Subscriptions $subscriptions): void
    {
        $now = now();

        $this->remindTrials($subscriptions, $now);

        Subscription::query()
            ->where('state', SubscriptionState::TRIAL)
            ->where('trial_ends_at', '<=', $now)
            // By id: expiring a row moves it out of this filter, and offset
            // pages would then skip the rows that slid into its place.
            ->lazyById()
            ->each(function (Subscription $subscription) use ($subscriptions) {
                // To the Free plan when one is published (spec 044), which sends
                // its own notice; read-only otherwise, with the "trial ended" one.
                if ($subscriptions->moveToFree($subscription, 'trial_ended')->state === SubscriptionState::EXPIRED) {
                    $this->remind($subscriptions, $subscription, ['ended'], 0);
                }
            });

        Subscription::query()
            ->where('state', SubscriptionState::CANCELLED)
            ->whereHas('currentPeriod', fn ($period) => $period->where('ends_at', '<=', $now))
            ->lazyById()
            ->each(fn (Subscription $subscription) => $subscriptions->moveToFree($subscription, 'cancellation_ended'));

        // Grace keeps renewing; a billing suspension pauses it (spec 036).
        Subscription::query()
            ->whereIn('state', SubscriptionState::renewing())
            ->whereHas('currentPeriod', fn ($period) => $period->where('ends_at', '<=', $now))
            ->lazyById()
            ->each(fn (Subscription $subscription) => $subscriptions->renew($subscription, $now));
    }

    /**
     * The closest reminder that is due, once: a trial first seen 20 hours from
     * its end gets the 1-day mail only, and the 3-day one is marked as passed.
     */
    private function remindTrials(Subscriptions $subscriptions, CarbonInterface $now): void
    {
        $days = config('billing.trial_reminder_days');

        Reminders::within(Subscription::query()->where('state', SubscriptionState::TRIAL), 'trial_ends_at', $days, $now)
            ->each(function (Subscription $subscription) use ($subscriptions, $now, $days) {
                [$due, $keys] = Reminders::due($days, $subscription->trial_ends_at, $now);

                $this->remind($subscriptions, $subscription, $keys, $due);
            });
    }

    /**
     * Send one reminder once, recording it (and any earlier one it replaces)
     * on the subscription. The first key is the reminder being sent.
     *
     * @param  list<string>  $keys
     */
    private function remind(Subscriptions $subscriptions, Subscription $subscription, array $keys, int $daysLeft): void
    {
        $sent = $subscriptions->locked($subscription, function (Subscription $locked) use ($keys) {
            $reminders = $locked->trial_reminders_sent ?? [];

            if (in_array($keys[0], $reminders, true)) {
                return false;
            }

            $locked->forceFill(['trial_reminders_sent' => array_values(array_unique([...$reminders, ...$keys]))])->save();

            return true;
        });

        if (! $sent) {
            return;
        }

        app(StaffNotices::class)->trialEnding($subscription, $daysLeft, app(PlanCatalogue::class)->freeFallback() !== null);
    }
}
