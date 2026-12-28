<?php

namespace App\Support\Import;

use App\Enums\ImportDecimalMark;

/**
 * Reads the amounts spreadsheets hold, and refuses rather than guesses: a
 * value is never read as a different number than the one written.
 */
class AmountParser
{
    /** The largest value a decimal(12,2) column holds. */
    public const MAX = 9999999999.99;

    /**
     * An amount read with the decimal mark named: the other mark may only
     * group thousands in threes. Anything else is null (016, FR-018).
     */
    public static function marked(string $value, ImportDecimalMark $decimalMark): ?string
    {
        [$decimal, $thousands] = $decimalMark === ImportDecimalMark::COMMA ? [',', '.'] : ['.', ','];
        $d = preg_quote($decimal, '/');
        $t = preg_quote($thousands, '/');

        if (! preg_match("/^-?(\d{1,3}({$t}\d{3})+|\d+)({$d}\d+)?$/", $value)) {
            return null;
        }

        return str_replace([$thousands, $decimal], ['', '.'], $value);
    }

    /**
     * An amount of money received (spec 049): "." is the decimal mark, at
     * most two decimals, above zero. Null for anything else.
     */
    public static function money(mixed $raw): ?string
    {
        // A number cell arrives as a float, which may carry binary noise.
        if (is_int($raw) || is_float($raw)) {
            if (abs(round($raw, 2) - $raw) > 1e-9) {
                return null;
            }
            $value = number_format((float) $raw, 2, '.', '');
        } else {
            $value = self::marked(trim(Digits::numeric((string) $raw)), ImportDecimalMark::DOT);
        }

        if ($value === null || ! preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
            return null;
        }

        $amount = (float) $value;

        return $amount > 0 && $amount <= self::MAX ? number_format($amount, 2, '.', '') : null;
    }
}
