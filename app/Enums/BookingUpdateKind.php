<?php

namespace App\Enums;

/**
 * What a guest is told about their booking (spec 048). Each has its fixed
 * text in lang/{en,ar}/booking_updates.php.
 */
enum BookingUpdateKind: string
{
    case CONFIRMED = 'confirmed';
    case DECLINED = 'declined';                             // staff turned down a booking that waited for them
    case MOVED = 'moved';                                   // another date, time or activity
    case CANCELLED = 'cancelled';
    case CANCELLED_ON_REQUEST = 'cancelled_on_request';     // the guest had asked for it
    case RESERVATION_ENDED = 'reservation_ended';           // cancelled with its reservation
    case CANCELLATION_DECLINED = 'cancellation_declined';   // the guest asked; the booking stands

    /**
     * The booking is over, so nothing still unsent about it matters.
     */
    public function endsBooking(): bool
    {
        return in_array($this, [self::DECLINED, self::CANCELLED, self::CANCELLED_ON_REQUEST, self::RESERVATION_ENDED], true);
    }
}
