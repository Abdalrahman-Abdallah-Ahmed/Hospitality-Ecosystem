<?php

namespace App\Enums;

/**
 * How a hotel confirms the activity bookings guests make on WhatsApp
 * (spec 048). A free-text booking waits for staff under either, because its
 * places cannot be checked.
 */
enum BookingConfirmationMode: string
{
    case INSTANT = 'instant';                 // confirmed at once when places are free
    case STAFF_APPROVAL = 'staff_approval';   // each one waits for staff
}
