<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Who holds admin access in an account changed (spec 037, N7): a user became
 * an admin, stopped being one, was removed, or the owner role moved. Told to
 * the account owner and the user concerned, even when one of them made the
 * change. Mandatory, in the inbox and by email.
 */
class AdminChangedNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public const PROMOTED = 'promoted';

    public const DEMOTED = 'demoted';

    public const REMOVED = 'removed';

    public const OWNER_CHANGED = 'owner_changed';

    /** @param  self::PROMOTED|self::DEMOTED|self::REMOVED|self::OWNER_CHANGED  $change */
    public function __construct(public string $userId, public string $userName, public string $change)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::ACCOUNT_ADMIN_CHANGED;
    }

    public function hotelId(): ?string
    {
        return null;
    }

    public function title(): string
    {
        return __('notifications.account_admin_changed_title');
    }

    public function body(): string
    {
        return __("notifications.account_admin_changed_body_{$this->change}", ['user' => $this->userName]);
    }

    public function extra(): array
    {
        return ['user_id' => $this->userId, 'change' => $this->change];
    }
}
