<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionState;
use App\Exceptions\BillingRuleException;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\PlanVersion;
use App\Models\Room;
use App\Models\Subscription;

/**
 * How many hotels and rooms an account may hold (spec 044, FR-014): a trial's
 * own limits, otherwise its plan's terms; null means no limit. Every path that
 * adds a hotel or a room to an existing account calls this first. Replaces
 * spec 034's TrialLimits, whose hotel refusal keeps its `trial_hotel_limit`
 * reason on a trial.
 */
class PlanLimits
{
    /**
     * Call inside the transaction that adds the hotel, with the rooms it
     * brings (a hotel moved in or restored keeps its rooms): the account row
     * is locked first, so two additions at once cannot both pass on the same
     * count.
     */
    public function assertCanAddHotel(HotelGroup $account, int $rooms = 0): void
    {
        $subscription = $this->lockedSubscription($account);

        if (! $breach = $this->breach($account, $subscription?->maxHotels(), $subscription?->maxRooms(), addHotels: 1, addRooms: $rooms)) {
            return;
        }

        if ($breach['limit'] === 'hotels' && $subscription->state === SubscriptionState::TRIAL) {
            throw new BillingRuleException(__('billing.trial_hotel_limit'), 422, 'trial_hotel_limit');
        }

        $this->refuse($breach);
    }

    /** Call inside the transaction that adds $count rooms to $hotel, as for hotels. */
    public function assertCanAddRooms(Hotel $hotel, int $count = 1): void
    {
        if ($count < 1) {
            return;
        }

        $account = $hotel->hotelGroup;

        if ($breach = $this->breach($account, null, $this->lockedSubscription($account)?->maxRooms(), addRooms: $count)) {
            $this->refuse($breach);
        }
    }

    /** Refuse a move to a version whose limits the account is over (FR-015a). */
    public function assertFits(HotelGroup $account, PlanVersion $version): void
    {
        if ($breach = $this->breach($account, $version->max_hotels, $version->max_rooms)) {
            $this->refuse($breach);
        }
    }

    /** Whether the account's hotels and rooms fit a version's limits (FR-015a). */
    public function fits(HotelGroup $account, PlanVersion $version): bool
    {
        return $this->breach($account, $version->max_hotels, $version->max_rooms) === null;
    }

    /**
     * The account's limits and what it holds now, as the subscription
     * screens show them (spec 044).
     *
     * @return array{hotels: array{max: ?int, current: int}, rooms: array{max: ?int, current: int}}
     */
    public function usage(Subscription $subscription): array
    {
        $account = $subscription->account;

        return [
            'hotels' => ['max' => $subscription->maxHotels(), 'current' => $this->count($account, 'hotels')],
            'rooms' => ['max' => $subscription->maxRooms(), 'current' => $this->count($account, 'rooms')],
        ];
    }

    /**
     * The first limit the account is over, or would be over after adding
     * these hotels and rooms. Counts only what has a limit.
     *
     * @return array{limit: 'hotels'|'rooms', max: int, current: int}|null
     */
    private function breach(HotelGroup $account, ?int $maxHotels, ?int $maxRooms, int $addHotels = 0, int $addRooms = 0): ?array
    {
        $limits = ['hotels' => [$maxHotels, $addHotels], 'rooms' => [$maxRooms, $addRooms]];

        foreach ($limits as $limit => [$max, $adding]) {
            if ($max === null) {
                continue;
            }

            $current = $this->count($account, $limit);

            if ($current + $adding > $max) {
                return ['limit' => $limit, 'max' => $max, 'current' => $current];
            }
        }

        return null;
    }

    /** @param  array{limit: 'hotels'|'rooms', max: int, current: int}  $breach */
    private function refuse(array $breach): never
    {
        throw new BillingRuleException(__("billing.plan_limit_{$breach['limit']}", ['max' => $breach['max']]), 422, 'plan_limit', $breach);
    }

    private function lockedSubscription(HotelGroup $account): ?Subscription
    {
        HotelGroup::query()->whereKey($account->id)->lockForUpdate()->first();

        return $account->subscription()->first();
    }

    /** @param  'hotels'|'rooms'  $what */
    private function count(HotelGroup $account, string $what): int
    {
        return $what === 'hotels'
            ? Hotel::query()->where('hotel_group_id', $account->id)->count()
            : Room::query()->ofAccount($account->id)->count();
    }
}
