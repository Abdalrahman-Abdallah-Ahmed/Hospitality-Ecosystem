<?php

namespace App\Enums;

/** Whether a hotel's setup wizard has been applied (spec 033). */
enum HotelSetupStatus: string
{
    case NOT_COMPLETED = 'not_completed';
    case COMPLETED = 'completed';
}
