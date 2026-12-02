<?php

namespace App\Policies;

use App\Models\Hotel;
use App\Models\Subscription;
use App\Models\User;

/**
 * Who sees and changes an account's subscription (spec 034, R13).
 *
 * Billing is account-level and money-bearing, so it is not a grantable staff
 * permission (CLAUDE.md, access control item 4): employees never see it.
 * Viewing needs the owner, or an admin who reaches every hotel of the account,
 * because orders list every hotel by name and room count. Changing needs the
 * owner.
 */
class SubscriptionPolicy
{
    public function view(User $user, Subscription $subscription): bool
    {
        if (! $this->inAccount($user, $subscription)) {
            return false;
        }

        if ($user->isOwner()) {
            return true;
        }

        if (! $user->isAdmin()) {
            return false;
        }

        return ! Hotel::query()
            ->where('hotel_group_id', $subscription->hotel_group_id)
            ->whereNotIn('id', $user->accessibleHotelIds() ?? [])
            ->exists();
    }

    public function change(User $user, Subscription $subscription): bool
    {
        return $user->isOwner() && $this->inAccount($user, $subscription);
    }

    private function inAccount(User $user, Subscription $subscription): bool
    {
        return $user->account()?->id === $subscription->hotel_group_id;
    }
}
