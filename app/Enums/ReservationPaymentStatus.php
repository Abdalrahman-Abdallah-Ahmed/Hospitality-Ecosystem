<?php

namespace App\Enums;

/**
 * How much of a reservation's value was received (spec 051). Worked out by
 * ReservationBalance, never stored.
 */
enum ReservationPaymentStatus: string
{
    case NOT_PAID = 'not_paid';
    case PARTLY_PAID = 'partly_paid';
    case PAID = 'paid';
}
