<?php

namespace App\Services\Notifications;

use App\Enums\GroupRole;
use App\Enums\NotificationKind;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Hotel;
use App\Models\User;
use App\Support\Billing\AccountRecipients;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Who receives a staff notice (spec 037, research R2): the users who reach
 * the event's hotel and hold the permission to act on it, never a super
 * admin, a suspended user or the user who caused the event. Every staff
 * notice picks its recipients here.
 *
 * A user's permissions are read from their own staff role whatever hotel
 * the request works in, so an employee whose role belongs to their home
 * hotel still counts in a member hotel.
 */
class NotificationRecipients
{
    /**
     * @return Collection<int, User>
     */
    public function holding(Permission $permission, string $hotelId, ?User $actor = null): Collection
    {
        return $this->eligible(User::query()->attachedToHotel([$hotelId]), $actor)
            ->filter(fn (User $user) => $user->hasPermission($permission))
            ->values();
    }

    /**
     * The holders of the kind's permission or, when there are none, the
     * hotel's admins, then the account owner. A fallback is logged so the gap
     * can be looked into (FR-004).
     *
     * @return Collection<int, User>
     */
    public function forKind(NotificationKind $kind, string $hotelId, ?User $actor = null): Collection
    {
        $users = $this->holding($kind->permission(), $hotelId, $actor);

        if ($users->isNotEmpty()) {
            return $users;
        }

        $hotel = Hotel::withTrashed()->find($hotelId);
        $fallback = 'admins';
        $users = $hotel ? $this->eligible($hotel->admins(), $actor) : collect();

        if ($users->isEmpty()) {
            $fallback = 'owner';
            $owner = $hotel ? AccountRecipients::owner($hotel->hotel_group_id) : null;
            $users = $owner ? $this->eligible(User::query()->whereKey($owner->getKey()), $actor) : collect();
        }

        Log::warning('A notice had no eligible recipient; sent to the fallback.', [
            'kind' => $kind->value,
            'hotel_id' => $hotelId,
            'fallback' => $users->isEmpty() ? 'none' : $fallback,
        ]);

        return $users;
    }

    /**
     * The hotel's admins and the account owner, for notices that only they act
     * on whatever a staff role grants (spec 039: the AI cap and credit limit).
     *
     * @return Collection<int, User>
     */
    public function adminsAndOwner(string $hotelId): Collection
    {
        $hotel = Hotel::withTrashed()->find($hotelId);

        if (! $hotel) {
            return collect();
        }

        $admins = $this->eligible($hotel->admins());
        $owner = AccountRecipients::owner($hotel->hotel_group_id);
        $owners = $owner ? $this->eligible(User::query()->whereKey($owner->getKey())) : collect();

        return $admins->merge($owners)->unique(fn (User $user) => $user->getKey())->values();
    }

    /**
     * A named person (assignee, uploader, requester, creator), kept only
     * while they still reach the hotel (FR-002).
     *
     * @return Collection<int, User>
     */
    public function person(?User $user, string $hotelId, ?User $actor = null): Collection
    {
        if ($user === null) {
            return collect();
        }

        return $this->eligible(User::query()->whereKey($user->getKey())->attachedToHotel([$hotelId]), $actor);
    }

    /**
     * The account owner, for notices about the account itself (billing,
     * admins, statements), which belong to no hotel.
     *
     * @return Collection<int, User>
     */
    public function owner(string $accountId, ?User $actor = null): Collection
    {
        return $this->eligible(User::query()->where('hotel_group_id', $accountId)->where('group_role', GroupRole::OWNER), $actor);
    }

    /**
     * A named person told about their own account, whatever hotel they
     * reach (an admin change, a support session).
     *
     * @return Collection<int, User>
     */
    public function account(?User $user): Collection
    {
        return $user ? $this->eligible(User::query()->whereKey($user->getKey())) : collect();
    }

    /**
     * The same check at delivery time (FR-003), in one query. A notice sent
     * to a named person is rechecked for hotel reach only: they may receive
     * it without holding the kind's permission.
     */
    public function stillEligible(User $user, NotificationKind $kind, ?string $hotelId): bool
    {
        $query = User::query()->whereKey($user->getKey());
        $fresh = $this->eligible($hotelId === null ? $query : $query->attachedToHotel([$hotelId]))->first();

        if ($fresh === null) {
            return false;
        }

        // The owner is the last fallback (FR-004), with or without the permission.
        if ($hotelId === null || $kind->hasNamedRecipient() || $kind->permission() === null || $fresh->isOwner()) {
            return true;
        }

        return $fresh->hasPermission($kind->permission());
    }

    /**
     * The users of the query who may receive anything, without the actor,
     * with their own staff role and email choices loaded.
     *
     * @param  Builder<User>  $query
     * @return Collection<int, User>
     */
    private function eligible(Builder $query, ?User $actor = null): Collection
    {
        return $query
            ->where('role', '!=', UserRole::SUPER_ADMIN)
            ->whereNotIn('id', User::query()->refusedBySuspension()->select('id'))
            ->when($actor, fn (Builder $q) => $q->whereKeyNot($actor->getKey()))
            ->with([
                'staffRole' => fn ($role) => $role->withoutGlobalScope('hotel'),
                'notificationPreferences',
            ])
            ->get();
    }
}
