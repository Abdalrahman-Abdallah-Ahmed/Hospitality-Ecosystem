<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use App\Support\Settings\SettingsSection;

/**
 * Who may read and change settings (spec 039, research R3).
 *
 * - A hotel section: its own Permission case, in the hotel the request works
 *   in (spec 025). Admins hold every permission.
 * - The account level: admins of the account read it, the owner alone writes
 *   it. No Permission case: it sets what every hotel inherits, the credit
 *   budget and the two-factor rule, which control spend and access
 *   (CLAUDE.md, access control rule 4).
 */
class SettingsPolicy
{
    use ChecksPermissions;

    public function view(User $user, SettingsSection $section, Hotel $hotel): bool
    {
        return $this->allowsInHotel($user, $section->viewPermission(), $hotel);
    }

    public function update(User $user, SettingsSection $section, Hotel $hotel): bool
    {
        return $this->allowsInHotel($user, $section->updatePermission(), $hotel);
    }

    public function viewAccount(User $user, SettingsSection $section, HotelGroup $account): bool
    {
        // An admin other than the owner may have no account of their own: the
        // account is the one of the hotel the request works in.
        return ($user->isOwner() || $user->isAdmin()) && $user->hotel?->hotel_group_id === $account->getKey();
    }

    public function updateAccount(User $user, SettingsSection $section, HotelGroup $account): bool
    {
        return $user->isOwner() && $user->hotel_group_id === $account->getKey();
    }

    /**
     * allows() compares a record's hotel_id, which a hotel does not have, so
     * the hotel itself is compared with the hotel the request works in.
     */
    private function allowsInHotel(User $user, ?Permission $permission, Hotel $hotel): bool
    {
        return $permission !== null
            && $this->allows($user, $permission)
            && $hotel->getKey() === $user->hotel?->getKey();
    }
}
