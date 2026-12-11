<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserDevice;
use App\Notifications\LoginAlertNotification;
use App\Services\Notifications\NotificationRecipients;
use App\Services\Notifications\StaffNotices;

/**
 * Known devices and the login alert (spec 039, FR-040): a sign-in from a
 * device the user has not used before emails them. Their very first sign-in
 * is no alert.
 */
class DeviceRecognition
{
    public function __construct(
        private readonly StaffNotices $notices,
        private readonly NotificationRecipients $recipients,
    ) {}

    /** `$userAgent` arrives cut to 512 characters by SessionIssuer. */
    public function seen(User $user, ?string $userAgent, ?string $deviceName, ?string $ip): void
    {
        $first = ! UserDevice::query()->where('user_id', $user->getKey())->exists();

        $device = UserDevice::query()->firstOrCreate(
            ['user_id' => $user->getKey(), 'fingerprint' => hash('sha256', ($userAgent ?? '').'|'.($deviceName ?? ''))],
            ['user_agent' => $userAgent, 'last_ip' => $ip, 'first_seen_at' => now(), 'last_seen_at' => now()],
        );

        if (! $device->wasRecentlyCreated) {
            $device->update(['last_seen_at' => now(), 'last_ip' => $ip]);

            return;
        }

        if ($first) {
            return;
        }

        $this->notices->deliver(
            "login-alert:{$device->getKey()}",
            $this->recipients->account($user),
            new LoginAlertNotification($deviceName ?? $userAgent, $ip, now()),
        );
    }
}
