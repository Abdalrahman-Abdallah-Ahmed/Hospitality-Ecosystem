<?php

namespace App\Services\Notifications;

use App\Enums\NotificationKind;
use App\Models\Hotel;
use App\Models\User;
use App\Support\Settings\HotelSettings;
use App\Support\TimeWindow;
use Carbon\CarbonInterface;

/**
 * Whether a notice also goes by email (spec 039, research R7): the kind's own
 * rules, then the user's choice, then the hotel's default, then the platform
 * default; and never in the user's quiet hours unless the notice needs
 * someone now.
 */
class NotificationChannels
{
    public function email(User $user, NotificationKind $kind, ?Hotel $hotel): bool
    {
        if (! $kind->hasMail()) {
            return false;
        }

        if ($kind->mandatory()) {
            return true;
        }

        $choice = $user->notificationPreferences->firstWhere('kind', $kind)?->email;

        if ($choice !== null) {
            return (bool) $choice;
        }

        return (bool) ($hotel ? HotelSettings::for($hotel)->emailDefault($kind) : $kind->emailByDefault());
    }

    /**
     * Inside the user's quiet hours, in the notice's hotel's time, or their
     * home hotel's for a notice with no hotel. A window may run past midnight;
     * equal start and end mean none.
     */
    public function inQuietHours(User $user, ?Hotel $hotel, ?CarbonInterface $now = null): bool
    {
        $window = $user->quietHours();

        if ($window === null || $window['start'] === $window['end']) {
            return false;
        }

        $timezone = ($hotel ? $hotel->timezone : Hotel::withTrashed()->whereKey($user->hotel_id)->value('timezone')) ?: 'UTC';

        return TimeWindow::contains($window['start'], $window['end'], ($now ?? now())->copy()->setTimezone($timezone)->format('H:i'));
    }
}
