<?php

namespace App\Enums;

/** Room count band asked of hotels on the second setup screen (spec 033). */
enum PropertySize: string
{
    case UP_TO_20 = 'up_to_20';
    case FROM_21_TO_80 = 'from_21_to_80';
    case OVER_80 = 'over_80';
}
