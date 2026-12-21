<?php

namespace App\Enums;

/**
 * What an activity's price covers (spec 046).
 */
enum PriceBasis: string
{
    case PER_PERSON = 'per_person';     // multiplied by the party size
    case PER_BOOKING = 'per_booking';   // one price, whatever the party size
}
