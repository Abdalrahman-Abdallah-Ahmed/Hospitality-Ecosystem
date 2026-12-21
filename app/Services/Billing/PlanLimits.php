<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionState;
use App\Exceptions\BillingRuleException;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\PlanVersion;
use App\Models\Room;
use App\Models\Subscription;
use Illuminate\Support\Collection;

/**
 * How many hotels an account may hold, and how many rooms each hotel may hold
 * (spec 044, FR-014; per hotel since spec 045): a trial's own limits, otherwise
 * its plan's terms; null means no limit. Every path that adds a hotel or a room
 * to an existing account calls this first, and no other class counts hotels or
 * rooms for a limit. Replaces spec 034's TrialLimits, whose hotel refusal keeps
 * its `trial_hotel_limit` reason on a trial.
 *
 * Every refusal carries one breach shape: `{ limit, max, current, hotel }`.
 */
class PlanLimits
{
    /**
     * Call inside the transaction that adds the hotel. A hotel moved in or
     * restored is passed as $joining, and its own rooms are checked against the
     * per-hotel limit (it may be soft-deleted). The account row is locked first,
     * so two additions at once cannot both pass on the same count.
     */
    public function assertCanAddHotel(HotelGroup $account, ?Hotel $joining = null): void
    {
        $subscription = $this->lockedSubscription($account);
        $maxHotels = $subscription?->maxHotels();
        $current = Hotel::query()->where('hotel_group_id', $account->id)->count();

        if ($maxHotels !== null && $current + 1 > $maxHotels) {
            $breach = ['limit' => 'hotels', 'max' => $maxHotels, 'current' => $current, 'hotel' => null];

            if ($subscription->state === SubscriptionState::TRIAL) {
                throw new BillingRuleException(__('billing.trial_hotel_limit'), 422, 'trial_hotel_limit', $breach);
            }

            $this->refuse($breach);
        }

        $maxRooms = $subscription?->maxRoomsPerHotel();

        if ($joining && $maxRooms !== null && ($rooms = $this->roomsOf($joining)) > $maxRooms) {
            $this->refuse(['limit' => 'rooms', 'max' => $maxRooms, 'current' => $rooms, 'hotel' => ['id' => $joining->id, 'name' => $joining->name]]);
        }
    }

    /** Call inside the transaction that adds $count rooms to $hotel; only that hotel's own rooms count. */
    public function assertCanAddRooms(Hotel $hotel, int $count = 1): void
    {
        if ($count < 1) {
            return;
        }

        $maxRooms = $this->lockedSubscription($hotel->hotelGroup)?->maxRoomsPerHotel();

        if ($maxRooms !== null && ($current = $this->roomsOf($hotel)) + $count > $maxRooms) {
            $this->refuse(['limit' => 'rooms', 'max' => $maxRooms, 'current' => $current, 'hotel' => ['id' => $hotel->id, 'name' => $hotel->name]]);
        }
    }

    /** Refuse a move to a version whose limits the account is over (FR-015a). */
    public function assertFits(HotelGroup $account, PlanVersion $version): void
    {
        if ($breach = $this->breachOf($account, $version)) {
            $this->refuse($breach);
        }
    }

    /** Whether the account's hotels and rooms fit a version's limits (FR-015a). */
    public function fits(HotelGroup $account, PlanVersion $version): bool
    {
        return $this->breachOf($account, $version) === null;
    }

    /**
     * The first limit of $version the account is over, or null when it fits
     * (spec 045): the hotel count first, then the fullest live hotel against the
     * rooms-per-hotel limit, so a refusal names the hotel that needs the most
     * rooms. Only this account's hotels are ever counted or named.
     *
     * @return array{limit: 'hotels'|'rooms', max: int, current: int, hotel: array{id: string, name: string}|null}|null
     */
    public function breachOf(HotelGroup $account, PlanVersion $version): ?array
    {
        $hotels = $this->roomsByHotel($account);

        if ($version->max_hotels !== null && $hotels->count() > $version->max_hotels) {
            return ['limit' => 'hotels', 'max' => $version->max_hotels, 'current' => $hotels->count(), 'hotel' => null];
        }

        $fullest = $version->max_rooms_per_hotel === null ? null : $hotels->sortByDesc('current')->first();

        return $fullest && $fullest['current'] > $version->max_rooms_per_hotel
            ? ['limit' => 'rooms', 'max' => $version->max_rooms_per_hotel, 'current' => $fullest['current'], 'hotel' => ['id' => $fullest['id'], 'name' => $fullest['name']]]
            : null;
    }

    /**
     * The account's limits and what each hotel holds now, as the subscription
     * screens show them (spec 044, 045). Hotels are ordered by name, those with
     * no rooms included.
     *
     * @return array{hotels: array{max: ?int, current: int}, rooms_per_hotel: array{max: ?int, hotels: list<array{id: string, name: string, current: int}>}}
     */
    public function usage(Subscription $subscription): array
    {
        $hotels = $this->roomsByHotel($subscription->account);

        return [
            'hotels' => ['max' => $subscription->maxHotels(), 'current' => $hotels->count()],
            'rooms_per_hotel' => ['max' => $subscription->maxRoomsPerHotel(), 'hotels' => $hotels->values()->all()],
        ];
    }

    /** @param  array{limit: 'hotels'|'rooms', max: int, current: int, hotel: array{id: string, name: string}|null}  $breach */
    private function refuse(array $breach): never
    {
        throw new BillingRuleException(__("billing.plan_limit_{$breach['limit']}", ['max' => $breach['max'], 'current' => $breach['current'], 'hotel' => $breach['hotel']['name'] ?? '']), 422, 'plan_limit', $breach);
    }

    private function lockedSubscription(HotelGroup $account): ?Subscription
    {
        HotelGroup::query()->whereKey($account->id)->lockForUpdate()->first();

        return $account->subscription()->first();
    }

    /** One hotel's rooms, whichever hotel the request works in (rooms are tenant-scoped, billing is not). */
    private function roomsOf(Hotel $hotel): int
    {
        return Room::query()->withoutGlobalScope('hotel')->where('hotel_id', $hotel->getKey())->count();
    }

    /**
     * Each live hotel of the account with its rooms, ordered by name, from one
     * query. Rooms are tenant-scoped, but billing is an account question, so
     * the request's hotel scope must not narrow the count.
     *
     * @return Collection<int, array{id: string, name: string, current: int}>
     */
    private function roomsByHotel(HotelGroup $account): Collection
    {
        return Hotel::query()
            ->where('hotels.hotel_group_id', $account->id)
            ->select('hotels.id', 'hotels.name')
            ->selectRaw('(SELECT count(*) FROM rooms WHERE rooms.hotel_id = hotels.id) AS rooms_count')
            ->orderBy('hotels.name')
            ->get()
            ->map(fn (Hotel $hotel) => ['id' => $hotel->id, 'name' => $hotel->name, 'current' => (int) $hotel->rooms_count]);
    }
}
