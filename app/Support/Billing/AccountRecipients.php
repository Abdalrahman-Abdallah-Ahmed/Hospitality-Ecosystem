<?php

namespace App\Support\Billing;

use App\Enums\GroupRole;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who hears about an account's billing: the owner and every admin of its
 * hotels (spec 035 clarification 2026-12-02). Shared by the credit notices
 * and the billing-standing notices (spec 036).
 */
class AccountRecipients
{
    /** @return Collection<int, User> */
    public static function for(string $accountId): Collection
    {
        $hotelIds = Hotel::query()->where('hotel_group_id', $accountId)->pluck('id')->all();

        return User::query()
            ->where('role', UserRole::ADMIN)
            ->where(fn (Builder $q) => $q
                ->attachedToHotel($hotelIds)
                // The owner of an account with no hotel yet.
                ->orWhere(fn (Builder $owner) => $owner->where('hotel_group_id', $accountId)->whereNotNull('group_role')))
            ->get();
    }

    /** The account owner alone, for notices about their own payments. */
    public static function owner(string $accountId): ?User
    {
        return User::query()->where('hotel_group_id', $accountId)->where('group_role', GroupRole::OWNER)->first();
    }
}
