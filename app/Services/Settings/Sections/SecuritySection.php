<?php

namespace App\Services\Settings\Sections;

use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\User;
use App\Services\Auth\TwoFactor;
use App\Services\Settings\SettingsSectionHandler;

/**
 * The account's security rules (spec 039, FR-038). When the owner starts to
 * require two-factor, the sessions of every admin who has not enrolled, the
 * owner's included, are held to it at once instead of at their next login.
 */
class SecuritySection extends SettingsSectionHandler
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function after(Hotel|HotelGroup $subject, array $changes): void
    {
        if (($changes['require_two_factor_for_admins']['to'] ?? null) !== true) {
            return;
        }

        /** @var HotelGroup $subject */
        User::query()
            ->whereNull('two_factor_confirmed_at')
            ->where(fn ($query) => $query
                ->where(fn ($admins) => $admins->where('role', UserRole::ADMIN)->attachedToHotel($subject->hotels()->pluck('id')->all()))
                ->orWhere(fn ($owner) => $owner->where('hotel_group_id', $subject->getKey())->whereNotNull('group_role')))
            ->get()
            ->each(fn (User $user) => $this->twoFactor->holdToRule($user));
    }
}
