<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an account owner their trial ends soon, or has ended (spec 034,
 * FR-016). English only, like every API message today (plan, Complexity
 * Tracking).
 */
class TrialEndingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  int  $daysLeft  0 when the trial has ended */
    public function __construct(public int $daysLeft) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting("Hello, {$notifiable->name}.");

        if ($this->daysLeft === 0) {
            return $mail->subject('Your trial has ended')
                ->line('Your free trial has ended, so your account is now read-only.')
                ->line('Choose a plan to keep creating reservations and to switch your AI concierge back on.');
        }

        return $mail->subject("Your trial ends in {$this->daysLeft} ".($this->daysLeft === 1 ? 'day' : 'days'))
            ->line("Your free trial ends in {$this->daysLeft} ".($this->daysLeft === 1 ? 'day' : 'days').'.')
            ->line('Choose a plan before then to keep everything running without a break.');
    }
}
