<?php

namespace App\Enums;

/** How long a billing period lasts. Monthly only in MVP (spec 034). */
enum BillingInterval: string
{
    case MONTH = 'month';
}
