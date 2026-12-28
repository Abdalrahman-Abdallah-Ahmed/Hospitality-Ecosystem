<?php

namespace App\Support\Billing;

use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * Exact arithmetic on minor units (spec 034, research R5). Every amount is a
 * whole number of piastres; a fraction is rounded half up, once per line.
 */
final class Money
{
    /** A fee times num/den, rounded to a whole minor unit. */
    public static function prorate(int $feeMinor, int $numerator, int $denominator): int
    {
        return BigRational::of($feeMinor)
            ->multipliedBy($numerator)
            ->dividedBy($denominator)
            ->toScale(0, RoundingMode::HalfUp)
            ->toInt();
    }

    /**
     * Decimal places of a currency's minor unit (ISO 4217). Two unless listed.
     */
    public static function minorUnits(string $currency): int
    {
        return match (strtoupper($currency)) {
            'JPY', 'KRW', 'VND', 'CLP', 'ISK', 'UGX', 'XAF', 'XOF' => 0,
            'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' => 3,
            default => 2,
        };
    }

    /** An amount to read, e.g. "1,140.00 EGP". */
    public static function format(int $minor, string $currency): string
    {
        $decimals = self::minorUnits($currency);

        return number_format($minor / 10 ** $decimals, $decimals).' '.$currency;
    }

    /** VAT on a net amount at a decimal rate such as "0.1400". */
    public static function vat(int $netMinor, string $rate): int
    {
        return BigRational::of($netMinor)
            ->multipliedBy(BigRational::of($rate))
            ->toScale(0, RoundingMode::HalfUp)
            ->toInt();
    }
}
