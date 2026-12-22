<?php

namespace App\Support\Activities;

use App\Models\Booking;
use Illuminate\Support\Collection;

/**
 * The upcoming bookings a change to an activity leaves without a place (spec
 * 048). Only a warning: nothing about the bookings changed, and on a day over
 * capacity it is for staff to say who moves, so all of that day's are listed.
 */
final readonly class ActivityImpact
{
    /**
     * @param  Collection<int, Booking>  $closed  bookings on a day or at a time it no longer runs
     * @param  list<array{date: string, capacity: int, booked: int, bookings: Collection<int, Booking>}>  $overCapacity
     */
    public function __construct(
        public Collection $closed = new Collection,
        public array $overCapacity = [],
    ) {}

    /** How many different bookings are listed. */
    public function count(): int
    {
        return $this->closed->concat(collect($this->overCapacity)->flatMap(fn (array $day) => $day['bookings']))
            ->unique('id')
            ->count();
    }
}
