<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\ChannelsByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Someone allowed to edit the user turned their two-factor login off
 * (spec 039, FR-039). Mandatory, so the user learns of it whatever they chose.
 */
class TwoFactorResetNotification extends Notification implements ShouldQueue
{
    use ChannelsByKind, Queueable;

    public function __construct(public string $resetBy)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::ACCOUNT_TWO_FACTOR_RESET;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('notifications.two_factor_reset_title'))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line(__('notifications.two_factor_reset_body', ['name' => $this->resetBy]));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => __('notifications.two_factor_reset_title'),
            'body' => __('notifications.two_factor_reset_body', ['name' => $this->resetBy]),
            'hotel_id' => null,
            'link' => null,
        ];
    }

    public function databaseType(object $notifiable): string
    {
        return $this->kind()->value;
    }
}
