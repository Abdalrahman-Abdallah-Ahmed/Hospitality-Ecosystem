<?php

namespace App\Support\Import;

use App\Enums\ImportDateOrder;
use App\Support\HotelTime;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Shared\Date as SpreadsheetDate;

/**
 * Reads a moment from one cell, or from a date cell and a time cell, in the
 * hotel's time (spec 055). A date without a time is refused, never read as
 * midnight: the time decides which guest a sale belongs to.
 */
class DateTimeParser
{
    public static function parse(mixed $raw, ImportDateOrder $order, ?string $timezone): ?CarbonImmutable
    {
        if (is_int($raw) || is_float($raw)) {
            // A whole number is a date with no time.
            return $raw < 1 || floor((float) $raw) === (float) $raw ? null : self::combine($raw, $raw, $order, $timezone);
        }

        $value = trim(Digits::ascii((string) $raw));

        return preg_match('/^(.+?)[ T]+(\d{1,2}:\d{2}(?::\d{2})?(?:\s*[ap]\.?m\.?)?)$/i', $value, $m)
            ? self::combine($m[1], $m[2], $order, $timezone)
            : null;
    }

    public static function combine(mixed $date, mixed $time, ImportDateOrder $order, ?string $timezone): ?CarbonImmutable
    {
        $day = DateParser::parse($date, $order);
        $clock = self::clock($time);

        return $day && $clock ? HotelTime::read($day->format('Y-m-d').' '.$clock, $timezone) : null;
    }

    /** `14:30`, `14:30:05`, `2:30 PM`, or a spreadsheet time, as H:i:s. */
    private static function clock(mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            return $raw < 0 || $raw >= DateParser::MAX_SERIAL ? null : SpreadsheetDate::excelToDateTimeObject($raw)->format('H:i:s');
        }

        if (! preg_match('/^(\d{1,2}):([0-5]\d)(?::([0-5]\d))?(?:\s*([ap])\.?m\.?)?$/i', trim(Digits::ascii((string) $raw)), $m)) {
            return null;
        }

        $hour = (int) $m[1];
        $half = strtolower($m[4] ?? '');

        if ($half !== '') {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = $hour % 12 + ($half === 'p' ? 12 : 0);
        }

        return $hour > 23 ? null : sprintf('%02d:%s:%s', $hour, $m[2], ($m[3] ?? '') ?: '00');
    }
}
