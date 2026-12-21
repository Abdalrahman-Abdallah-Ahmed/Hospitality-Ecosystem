<?php

namespace App\Enums;

/**
 * What happened to a reservation that cancelled its activity bookings
 * (spec 046). Stored on the booking, so undoing the change can say which
 * bookings it took with it. Null on a booking a person cancelled.
 */
enum BookingEndCause: string
{
    case RESERVATION_CANCELLED = 'reservation_cancelled';
    case RESERVATION_NO_SHOW = 'reservation_no_show';
    case EARLY_CHECK_OUT = 'early_check_out';
    case RESERVATION_DELETED = 'reservation_deleted';

    /**
     * The cancellation reason staff read on the booking.
     */
    public function reason(string $reservationCode): string
    {
        return match ($this) {
            self::RESERVATION_CANCELLED => "Reservation {$reservationCode} was cancelled.",
            self::RESERVATION_NO_SHOW => "Reservation {$reservationCode} was marked as a no-show.",
            self::EARLY_CHECK_OUT => "The guest of reservation {$reservationCode} checked out early.",
            self::RESERVATION_DELETED => "Reservation {$reservationCode} was deleted.",
        };
    }
}
