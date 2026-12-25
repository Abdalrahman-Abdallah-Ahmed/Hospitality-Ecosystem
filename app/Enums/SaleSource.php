<?php

namespace App\Enums;

/**
 * How a sale got into the list.
 */
enum SaleSource: string
{
    case MANUAL = 'manual';     // added by staff
    case BOOKING = 'booking';   // a booking marked as paid
    case IMPORT = 'import';     // the hotel's own POS, through the template
    case RESERVATION = 'reservation'; // a payment on a reservation (spec 051)
}
