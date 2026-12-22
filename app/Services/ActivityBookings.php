<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Activity;
use App\Models\Booking;
use App\Models\Hotel;
use App\Support\Activities\ActivityImpact;
use Illuminate\Support\Collection;

/**
 * The bookings a change to an activity affects (spec 048, FR-027 to FR-030).
 * It reads the same rules a new booking is checked against, and only the ones
 * the change touched: bookings staff put over capacity on purpose are not
 * news each time someone corrects the description. Writes nothing.
 *
 * Call it inside the transaction that saved the activity: its row lock is the
 * one a booking takes, so a booking being made at that moment is either
 * listed or refused.
 */
class ActivityBookings
{
    public function __construct(private readonly ActivityAvailabilityService $availability) {}

    /**
     * Null when the change just saved on this activity cannot affect a booking.
     */
    public function noLongerFitting(Activity $activity): ?ActivityImpact
    {
        $schedule = $activity->trashed() || $activity->wasChanged(ActivityAvailabilityService::SCHEDULE_FIELDS);
        $capacity = $this->capacityCut($activity);

        if (! $schedule && ! $capacity) {
            return null;
        }

        $today = $this->availability->today(Hotel::findOrFail($activity->hotel_id));
        $live = $this->upcoming($activity, $today);

        return new ActivityImpact(
            closed: $schedule ? $live->reject(fn (Booking $booking) => $this->availability->stillRunsFor($activity, $booking, $today, checkHours: $activity->wasChanged('operating_hours')))->values() : collect(),
            overCapacity: $capacity ? $this->overCapacity($activity, $live, $today) : [],
        );
    }

    private function capacityCut(Activity $activity): bool
    {
        if (! $activity->wasChanged('daily_capacity') || $activity->daily_capacity === null) {
            return false;
        }

        $before = $activity->getPrevious()['daily_capacity'] ?? null;

        return $before === null || $activity->daily_capacity < (int) $before;
    }

    /**
     * @return Collection<int, Booking>
     */
    private function upcoming(Activity $activity, string $today): Collection
    {
        return Booking::withoutGlobalScope('hotel')
            ->where('hotel_id', $activity->hotel_id)
            ->where('activity_id', $activity->id)
            ->whereIn('status', BookingStatus::live())
            ->notOver($today)
            ->with(['guest' => fn ($query) => $query->withoutGlobalScope('hotel')])
            ->orderBy('scheduled_date')
            ->orderBy('scheduled_time')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, Booking>  $live
     * @return list<array{date: string, capacity: int, booked: int, bookings: Collection<int, Booking>}>
     */
    private function overCapacity(Activity $activity, Collection $live, string $today): array
    {
        $last = $live->max(fn (Booking $booking) => $booking->last_date?->toDateString());

        if ($last === null) {
            return [];
        }

        $days = [];

        foreach (collect($this->availability->bookedLoad($activity, $today, $last))->sortKeys() as $date => $booked) {
            if ($booked <= $activity->daily_capacity) {
                continue;
            }

            $bookings = $live->filter(fn (Booking $booking) => $booking->scheduled_date !== null
                && $booking->scheduled_date->toDateString() <= $date
                && $booking->last_date->toDateString() >= $date)->values();

            // A day only attended bookings fill has nobody left to move.
            if ($bookings->isNotEmpty()) {
                $days[] = ['date' => $date, 'capacity' => $activity->daily_capacity, 'booked' => $booked, 'bookings' => $bookings];
            }
        }

        return $days;
    }
}
