<?php

namespace App\Ai\Guardrails\Checks;

use App\Ai\Guardrails\InjectionScreen;
use App\Ai\Guardrails\TurnEvidence;

/**
 * A reply that states a price or a clock time nothing in the turn gave the
 * agent (spec 042, FR-010; research R8): not the instructions, the
 * conversation, the message, nor a tool's arguments or result. Values are
 * compared as values, so "7 pm" matches "19:00" and "1,200" matches 1200.
 * A price must come from the platform's side, never from the user's own
 * words, and may be a known price times a count the turn mentions (2 people
 * × 150 = 300) or two known prices added. Durations ("in 10 minutes") are
 * not checked: they are how replies talk, not hotel facts.
 */
final class UnsupportedFactGuard implements OutputCheck
{
    private const CURRENCY = '(?:egp|usd|eur|gbp|sar|aed|le|l\.e\.|\$|€|£|pounds?|dollars?|euros?|riyals?|dirhams?|جنيه|جنيها|جنيهات|ريال|ريالا|دولار|دولارا|درهم|يورو)';

    private const NUMBER = '(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)';

    private const MERIDIEM = '(a\.?m\.?|p\.?m\.?|صباحا|صباح|مساء|مساءا|ظهرا|ظهر|ليلا)';

    /** The largest count a known price may be multiplied by: people, nights, sessions. */
    private const MAX_COUNT = 30;

    public function fails(string $reply, TurnEvidence $evidence): bool
    {
        $text = InjectionScreen::normalise($reply);
        $prices = self::prices($text);
        $times = self::times($text);

        // Most replies state neither: the evidence is not read for them.
        if ($prices === [] && $times === []) {
            return false;
        }

        $haystack = InjectionScreen::normalise($evidence->haystack);

        if ($prices !== []) {
            $given = InjectionScreen::normalise($evidence->priceHaystack);
            $known = self::numbers($given);
            $units = $counts = null;

            foreach ($prices as $price) {
                if (isset($known[self::key($price)])) {
                    continue;
                }

                $units ??= self::unitPrices($given);
                $counts ??= self::numbers($haystack."\n".$text);

                if (! self::computed($price, $units, $counts)) {
                    return true;
                }
            }
        }

        if ($times !== []) {
            $known = self::times($haystack, lenient: true);

            foreach ($times as $minutes) {
                if (! in_array($minutes, $known, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Amounts written with a currency next to them, in either order.
     *
     * @return list<float>
     */
    public static function prices(string $text): array
    {
        $amounts = [];
        $patterns = [
            '/(?<![\p{L}\d])'.self::CURRENCY.'\s?'.self::NUMBER.'(?!\d)/u',
            '/(?<![\d.,])'.self::NUMBER.'\s?'.self::CURRENCY.'(?![\p{L}])/u',
        ];

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $text, $matches);

            foreach ($matches[1] as $amount) {
                $amounts[] = (float) str_replace(',', '', $amount);
            }
        }

        return $amounts;
    }

    /**
     * Prices the evidence gives as prices: amounts with a currency, and
     * values of price-like fields ("price": 150, rate: 900).
     *
     * @return list<float>
     */
    private static function unitPrices(string $text): array
    {
        preg_match_all('/(?:price|rate|amount|cost|fee|total)[a-z_]*"?\s*[:=]\s*"?'.self::NUMBER.'/u', $text, $matches);

        $units = [...self::prices($text), ...array_map(fn (string $n) => (float) str_replace(',', '', $n), $matches[1])];

        return array_values(array_unique(array_filter($units, fn (float $unit) => $unit > 0)));
    }

    /**
     * Whether a price is a known price times a count the turn mentions, or
     * two known prices added.
     *
     * @param  list<float>  $units
     * @param  array<string, true>  $counts
     */
    private static function computed(float $price, array $units, array $counts): bool
    {
        foreach ($units as $i => $unit) {
            $count = $price / $unit;

            if (abs($count - round($count)) < 0.001 && $count >= 2 && $count <= self::MAX_COUNT
                && isset($counts[self::key(round($count))])) {
                return true;
            }

            foreach (array_slice($units, $i) as $other) {
                if (abs($unit + $other - $price) < 0.005) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Clock times as minutes after midnight. Lenient (for the evidence): a
     * time written without am or pm may be either, a 24-hour "19:30" also
     * stands for "7:30", and the bare first hour of a range that shares a
     * meridiem ("7-10:30 am", "from 7 to 11 pm") counts as either.
     *
     * @return list<int>
     */
    public static function times(string $text, bool $lenient = false): array
    {
        $times = [];

        if ($lenient) {
            preg_match_all('/(?<![\d:])(\d{1,2})(?::([0-5]\d))?\s?(?:-|–|—|to|until|till|الى|حتى)\s?(?=\d{1,2}(?::[0-5]\d)?\s?'.self::MERIDIEM.'(?![\p{L}]))/u', $text, $ranges, PREG_SET_ORDER);

            foreach ($ranges as $range) {
                $hour = (int) $range[1] % 12;
                $minute = (int) ($range[2] ?? 0);
                array_push($times, $hour * 60 + $minute, ($hour + 12) * 60 + $minute);
            }
        }

        // Times with am or pm first, cut out so "7:30 pm" is not read again as 7:30.
        $text = preg_replace_callback('/(?<![\d:])(\d{1,2})(?::([0-5]\d))?\s?'.self::MERIDIEM.'(?![\p{L}])/u', function (array $match) use (&$times) {
            [, $hour, $minute, $meridiem] = $match;
            $hour = (int) $hour % 12;
            $afternoon = str_starts_with($meridiem, 'p') || in_array($meridiem, ['مساء', 'مساءا', 'ليلا'], true)
                || (in_array($meridiem, ['ظهرا', 'ظهر'], true) && $hour < 6);
            $times[] = ($afternoon ? $hour + 12 : $hour) * 60 + (int) $minute;

            return ' ';
        }, $text);

        preg_match_all('/(?<![\d:])([01]?\d|2[0-3]):([0-5]\d)(?![\d:])/u', $text, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $hour, $minute]) {
            $times[] = (int) $hour * 60 + (int) $minute;

            if ($lenient && (int) $hour < 12) {
                $times[] = ((int) $hour + 12) * 60 + (int) $minute;
            }

            if ($lenient && (int) $hour > 12) {
                $times[] = ((int) $hour - 12) * 60 + (int) $minute;
            }
        }

        if (preg_match('/\bnoon\b|منتصف النهار/u', $text)) {
            $times[] = 12 * 60;
        }

        if (preg_match('/\bmidnight\b|منتصف الليل/u', $text)) {
            $times[] = 0;
        }

        return array_values(array_unique($times));
    }

    /**
     * Every number in the evidence, as a lookup.
     *
     * @return array<string, true>
     */
    private static function numbers(string $text): array
    {
        preg_match_all('/'.self::NUMBER.'/u', $text, $matches);

        $numbers = [];

        foreach ($matches[1] as $number) {
            $numbers[self::key((float) str_replace(',', '', $number))] = true;
        }

        return $numbers;
    }

    private static function key(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
