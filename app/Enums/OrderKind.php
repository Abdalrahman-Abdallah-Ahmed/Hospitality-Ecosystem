<?php

namespace App\Enums;

/** What an order charges for (spec 034). */
enum OrderKind: string
{
    case FIRST_PERIOD = 'first_period';
    case PERIOD = 'period';
    case UPGRADE = 'upgrade';
    case HOTEL_ADDED = 'hotel_added';
    case ADJUSTMENT = 'adjustment';
    case TOPUP = 'topup';             // a top-up pack (spec 035); has no lines
}
