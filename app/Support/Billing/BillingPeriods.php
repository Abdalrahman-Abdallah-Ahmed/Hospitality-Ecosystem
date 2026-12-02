<?php

namespace App\Support\Billing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Monthly periods anchored to the moment a subscription was activated (spec
 * 034, research R6). Each boundary is computed from the anchor, never from
 * the previous end, so an anchor on the 31st gives 28 Feb then 31 Mar.
 */
final class BillingPeriods
{
    /** The start of period $index (0 = the first). */
    public static function startOf(CarbonInterface $anchor, int $index): CarbonImmutable
    {
        return CarbonImmutable::instance($anchor)->addMonthsNoOverflow($index);
    }

    /** The end of period $index, which is the start of the next. */
    public static function endOf(CarbonInterface $anchor, int $index): CarbonImmutable
    {
        return self::startOf($anchor, $index + 1);
    }

    /** The index of the period that starts exactly at $start. */
    public static function indexOf(CarbonInterface $anchor, CarbonInterface $start): int
    {
        $index = 0;

        while (self::startOf($anchor, $index)->lt($start)) {
            $index++;
        }

        return $index;
    }
}
