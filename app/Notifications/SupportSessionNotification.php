<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\RoutedByKind;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Platform support started a session as this user (spec 037, N17): by email
 * only, never in the inbox the session can read. Mandatory. Never names the
 * super admin.
 */
class SupportSessionNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public function __construct(public CarbonInterface $startedAt)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::ACCOUNT_SUPPORT_SESSION;
    }

    public function hotelId(): ?string
    {
        return null;
    }

    public function title(): string
    {
        return __('notifications.account_support_session_title');
    }

    public function body(): string
    {
        return __('notifications.account_support_session_body', ['time' => $this->startedAt->utc()->format('Y-m-d H:i').' UTC']);
    }
}
