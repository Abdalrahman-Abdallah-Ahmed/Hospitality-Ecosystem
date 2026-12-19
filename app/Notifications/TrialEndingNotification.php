<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells an account owner their trial ends soon, or has ended (spec 034,
 * FR-016), by email and in the in-app list (spec 037, E6). Mandatory: the
 * email cannot be switched off.
 */
class TrialEndingNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    /**
     * @param  int  $daysLeft  0 when the trial has ended
     * @param  bool  $movesToFree  a Free plan is published, so the account moves to it at the end (spec 044)
     */
    public function __construct(public int $daysLeft, public bool $movesToFree = false) {}

    public function kind(): NotificationKind
    {
        return NotificationKind::BILLING_TRIAL_ENDING;
    }

    public function hotelId(): ?string
    {
        return null;
    }

    public function title(): string
    {
        return match ($this->daysLeft) {
            0 => __('notifications.billing_trial_ended_title'),
            1 => __('notifications.billing_trial_ending_title_one'),
            default => __('notifications.billing_trial_ending_title', ['days' => $this->daysLeft]),
        };
    }

    public function body(): string
    {
        return match (true) {
            $this->daysLeft === 0 => __('notifications.billing_trial_ended_body'),
            $this->movesToFree => __('notifications.billing_trial_ending_free_body'),
            default => __('notifications.billing_trial_ending_body'),
        };
    }

    public function extra(): array
    {
        return ['days_left' => $this->daysLeft, 'moves_to_free' => $this->movesToFree];
    }
}
