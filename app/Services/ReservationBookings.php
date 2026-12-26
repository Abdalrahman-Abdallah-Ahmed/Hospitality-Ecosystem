<?php

namespace App\Services;

use App\Enums\BookingEndCause;
use App\Enums\BookingStatus;
use App\Enums\ChargeModel;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Stay;
use App\Services\Bookings\BookingUpdates;
use App\Support\Bookings\AffectedBookings;
use App\Support\Localization\Locale;
use App\Support\Reservations\ReservationLifecycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The activity bookings of a reservation that ends (spec 046, FR-006 to
 * FR-010). A guest who cancelled, never came or left early will not use their
 * places, so what is still ahead is cancelled with the reservation. Prepaid
 * bookings are the exception: money changed hands, so staff decide.
 *
 * end() runs inside the transaction that ends the reservation, which holds
 * the reservation's lock; bookings are locked after it, in id order. The
 * preview reads the same query, so it cannot promise something else.
 *
 * Every query names the hotel: AI tools run without tenant context.
 */
class ReservationBookings
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly BookingUpdates $updates,
    ) {}

    /**
     * What ending the reservation would do to its bookings. With `$stayIds`,
     * what acting on just those rooms would: nothing, unless they are the
     * last ones. Writes nothing.
     *
     * @param  list<string>|null  $stayIds
     */
    public function affectedBy(Reservation $reservation, BookingEndCause $cause, ?array $stayIds = null): AffectedBookings
    {
        if ($stayIds !== null && ! $this->endsReservation($reservation, $cause, $stayIds)) {
            return new AffectedBookings;
        }

        return $this->split($this->ending($reservation, $cause)?->get() ?? collect());
    }

    /**
     * Cancels them. Call inside the transaction that ends the reservation.
     */
    public function end(Reservation $reservation, BookingEndCause $cause): AffectedBookings
    {
        $affected = $this->split($this->ending($reservation, $cause)?->reorder('id')->lockForUpdate()->get() ?? collect());

        if ($affected->cancelled->isEmpty()) {
            return $affected;
        }

        $reason = $cause->reason($reservation->reservation_id, Locale::forHotel(Hotel::findOrFail($reservation->hotel_id)));

        // One message per guest, however many of their bookings end (spec 048).
        foreach ($affected->cancelled->groupBy('guest_id') as $guestId => $bookings) {
            $batchId = (string) Str::uuid7();

            foreach ($bookings as $booking) {
                $this->bookings->cancel($booking, $reason, $cause, updateBatchId: $batchId);
            }

            $this->updates->send($batchId, $guestId);
        }

        return $affected;
    }

    /**
     * A no-show or cancellation was undone: the bookings it took stay
     * cancelled, because their places may be sold, but staff should know.
     */
    public function takenBy(Reservation $reservation, BookingEndCause $cause): AffectedBookings
    {
        return new AffectedBookings(needsAttention: $this->linkedTo($reservation)
            ->where('cancellation_cause', $cause->value)
            ->notOver($this->today($reservation))
            ->get());
    }

    /**
     * Live bookings the reservation's new dates leave outside the stay.
     */
    public function outsideDates(Reservation $reservation): AffectedBookings
    {
        return new AffectedBookings(needsAttention: $this->live($reservation)
            ->where(fn (Builder $query) => $query
                ->where('scheduled_date', '<', $reservation->arrival_date->toDateString())
                ->orWhere('last_date', '>', $reservation->departure_date->toDateString()))
            ->get());
    }

    /**
     * Null when it ends nothing: a guest leaving on the planned day or later.
     */
    private function ending(Reservation $reservation, BookingEndCause $cause): ?Builder
    {
        $today = $this->today($reservation);

        if ($cause === BookingEndCause::EARLY_CHECK_OUT) {
            return $today < $reservation->departure_date->toDateString()
                ? $this->live($reservation)->where('scheduled_date', '>', $today)
                : null;
        }

        return $this->live($reservation)->where(fn (Builder $query) => $query->whereNull('scheduled_date')->orWhere('last_date', '>=', $today));
    }

    private function live(Reservation $reservation): Builder
    {
        return $this->linkedTo($reservation)
            ->whereIn('status', BookingStatus::live());
    }

    /**
     * Linked to the reservation, or only to one of its stays.
     */
    private function linkedTo(Reservation $reservation): Builder
    {
        // Read first: with the ids at hand both links use their own index.
        $stayIds = Stay::withoutGlobalScope('hotel')->withTrashed()->where('reservation_id', $reservation->id)->pluck('id');

        return Booking::withoutGlobalScope('hotel')
            ->where('hotel_id', $reservation->hotel_id)
            ->where(fn (Builder $query) => $query
                ->where('reservation_id', $reservation->id)
                ->orWhereIn('stay_id', $stayIds))
            ->orderBy('scheduled_date')
            ->orderBy('scheduled_time')
            ->orderBy('id');
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     */
    private function split(Collection $bookings): AffectedBookings
    {
        [$prepaid, $rest] = $bookings->partition(fn (Booking $booking) => $booking->charge_model === ChargeModel::PREPAID);

        return new AffectedBookings(cancelled: $rest->values(), keptPrepaid: $prepaid->values());
    }

    /**
     * Whether acting on these rooms leaves none that keeps the reservation
     * going: the rule the change itself applies, asked of the other rooms.
     *
     * @param  list<string>  $stayIds
     */
    private function endsReservation(Reservation $reservation, BookingEndCause $cause, array $stayIds): bool
    {
        $others = Stay::withoutGlobalScope('hotel')
            ->where('reservation_id', $reservation->id)
            ->whereNotIn('id', $stayIds)
            ->with('reservationRoom')
            ->get();

        return $cause === BookingEndCause::RESERVATION_NO_SHOW
            ? ReservationLifecycle::isWholeNoShow($others)
            : ReservationLifecycle::isEmptied($others);
    }

    private function today(Reservation $reservation): string
    {
        return app(ActivityAvailabilityService::class)->today(Hotel::findOrFail($reservation->hotel_id));
    }
}
