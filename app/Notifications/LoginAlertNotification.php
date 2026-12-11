<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\ChannelsByKind;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The user's account signed in from a new device (spec 039, FR-040).
 * Mandatory, email only, sent even in quiet hours. Names the device, time and
 * IP; never a token.
 */
class LoginAlertNotification extends Notification implements ShouldQueue
{
    use ChannelsByKind, Queueable;

    public function __construct(
        public ?string $device,
        public ?string $ip,
        public CarbonInterface $at,
    ) {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::ACCOUNT_LOGIN_ALERT;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('notifications.login_alert_title'))
            ->greeting(__('notifications.greeting', ['name' => $notifiable->name]))
            ->line(__('notifications.login_alert_body', [
                'device' => $this->device ?: __('notifications.unknown_device'),
                'ip' => $this->ip ?? '-',
                'time' => $this->at->toDayDateTimeString().' UTC',
            ]));
    }

    public function databaseType(object $notifiable): string
    {
        return $this->kind()->value;
    }
}
