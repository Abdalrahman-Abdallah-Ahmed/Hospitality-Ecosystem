<?php

namespace App\Support\Bookings;

use App\Models\Booking;
use Illuminate\Support\Collection;

/**
 * What a change to a reservation did, or would do, to its activity bookings
 * (spec 046): the ones cancelled with it, the prepaid ones left for staff to
 * decide, and the ones staff should look at because the change did not touch
 * them.
 */
final readonly class AffectedBookings
{
    /**
     * @param  Collection<int, Booking>  $cancelled
     * @param  Collection<int, Booking>  $keptPrepaid
     * @param  Collection<int, Booking>  $needsAttention
     */
    public function __construct(
        public Collection $cancelled = new Collection,
        public Collection $keptPrepaid = new Collection,
        public Collection $needsAttention = new Collection,
    ) {}

    public function isEmpty(): bool
    {
        return $this->cancelled->isEmpty() && $this->keptPrepaid->isEmpty() && $this->needsAttention->isEmpty();
    }

    /**
     * Two parts of one change, such as several rooms checked out in turn.
     */
    public function merge(self $other): self
    {
        return new self(
            $this->cancelled->concat($other->cancelled),
            $this->keptPrepaid->concat($other->keptPrepaid),
            $this->needsAttention->concat($other->needsAttention),
        );
    }
}
