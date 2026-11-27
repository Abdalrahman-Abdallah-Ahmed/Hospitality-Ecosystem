<?php

namespace App\Enums;

/** The kind of property the owner picks on the first setup screen (spec 033). */
enum PropertyType: string
{
    case HOTEL = 'hotel';
    case RESORT = 'resort';
    case BNB = 'bnb';
    case HOSTEL = 'hostel';
    case APARTMENTS = 'apartments';
    case CAMP = 'camp';
}
