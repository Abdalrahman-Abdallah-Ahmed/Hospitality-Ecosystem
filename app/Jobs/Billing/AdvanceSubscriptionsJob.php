<?php

namespace App\Jobs\Billing;

use App\Enums\GroupRole;
use App\Enums\QueueLane;
use App\Enums\SubscriptionState;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\TrialEndingNotification;
use App\Services\Billing\Subscriptions;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Moves every subscription along in time (spec 034, R7): trial reminders,
 * expiry of trials and cancelled subscriptions, and renewal of active ones,
 * catching up on any run that was missed. Scheduled every 15 minutes.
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
                $subscriptions->expire($subscription);
                $this->remind($subscriptions, $subscription, ['ended'], 0);
            });

        Subscription::query()
            ->where('state', SubscriptionState::CANCELLED)
            ->whereHas('currentPeriod', fn ($period) => $period->where('ends_at', '<=', $now))
            ->lazyById()
            ->each(fn (Subscription $subscription) => $subscriptions->expire($subscription));

        Subscription::query()
            ->where('state', SubscriptionState::ACTIVE)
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
        sort($days);

        Subscription::query()
            ->where('state', SubscriptionState::TRIAL)
            ->where('trial_ends_at', '>', $now)
            ->where('trial_ends_at', '<=', $now->copy()->addDays(max($days)))
            ->each(function (Subscription $subscription) use ($subscriptions, $now, $days) {
                $left = $now->diffInSeconds($subscription->trial_ends_at) / 86400;
                $due = collect($days)->first(fn (int $day) => $left <= $day);
                $passed = array_values(array_map(fn (int $day) => "{$day}d", array_filter($days, fn (int $day) => $day >= $due)));

                $this->remind($subscriptions, $subscription, $passed, $due);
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

        User::query()
            ->where('hotel_group_id', $subscription->hotel_group_id)
            ->where('group_role', GroupRole::OWNER)
            ->first()
            ?->notify(new TrialEndingNotification($daysLeft));
    }
}
