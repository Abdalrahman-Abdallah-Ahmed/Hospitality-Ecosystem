<?php

namespace App\Enums;

/**
 * How one channel of a booking update ended (spec 048).
 */
enum BookingUpdateOutcome: string
{
    case SENDING = 'sending';               // the call was started; its result is not known
    case SENT = 'sent';
    case FAILED = 'failed';
    case OFF = 'off';                       // the hotel switched this channel off
    case WINDOW_CLOSED = 'window_closed';   // WhatsApp only: no message from the guest in 24 hours
    case NO_ADDRESS = 'no_address';         // no phone number, or no email address
}
