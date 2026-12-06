<?php

namespace App\Notifications;

use App\Enums\NotificationKind;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * An employee's access changed (spec 037, N15): a staff role assigned,
 * removed or replaced, or the permissions of their role edited. In their
 * inbox only, for their home hotel.
 */
class AccessChangedNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public const ROLE_CHANGED = 'role';

    public const PERMISSIONS_CHANGED = 'permissions';

    /** @param  self::ROLE_CHANGED|self::PERMISSIONS_CHANGED  $change */
    public function __construct(public string $hotel, public ?string $roleName, public string $change)
    {
        $this->afterCommit();
    }

    public function kind(): NotificationKind
    {
        return NotificationKind::ACCOUNT_ACCESS_CHANGED;
    }

    public function hotelId(): ?string
    {
        return $this->hotel;
    }

    public function title(): string
    {
        return __('notifications.account_access_changed_title');
    }

    public function body(): string
    {
        return match (true) {
            $this->change === self::PERMISSIONS_CHANGED => __('notifications.account_access_changed_body_permissions', ['role' => $this->roleName]),
            $this->roleName === null => __('notifications.account_access_changed_body_default'),
            default => __('notifications.account_access_changed_body', ['role' => $this->roleName]),
        };
    }

    public function extra(): array
    {
        return ['change' => $this->change, 'role' => $this->roleName];
    }
}
