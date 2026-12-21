<?php

namespace App\Enums;

/** What an order charges for (spec 034). */
enum OrderKind: string
{
    case FIRST_PERIOD = 'first_period';
    case PERIOD = 'period';
    case UPGRADE = 'upgrade';
    case HOTEL_ADDED = 'hotel_added'; // no longer created (spec 045); kept for orders already made
    case ADJUSTMENT = 'adjustment';
    case TOPUP = 'topup';             // a top-up pack (spec 035); has no lines

    /**
     * Whether an order of this kind can be paid or voided. An adjustment is
     * itself a correction: it is neither (spec 034).
     */
    public function isPayable(): bool
    {
        return $this !== self::ADJUSTMENT;
    }

    /**
     * Platform charges of a paying account, which fall due and can make it
     * overdue (spec 036, R4). A first order only delays a plan's start, a
     * top-up never makes an account overdue, and an adjustment cannot be paid.
     */
    public function fallsDue(): bool
    {
        return in_array($this, [self::PERIOD, self::UPGRADE, self::HOTEL_ADDED], true);
    }
}
