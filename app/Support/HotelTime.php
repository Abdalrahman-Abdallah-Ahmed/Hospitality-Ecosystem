<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Reads a moment the way the hotel means it: with no offset it is the hotel's
 * local time, what a guest or the desk means by "17:30". With an offset, or as
 * a date object, it is an instant and is converted.
 */
class HotelTime
{
    public static function read(DateTimeInterface|string $value, ?string $timezone): CarbonImmutable
    {
        $timezone = $timezone ?: 'UTC';

        return match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->setTimezone($timezone),
            (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', trim($value)) => CarbonImmutable::parse($value)->setTimezone($timezone),
            default => CarbonImmutable::parse($value, $timezone),
        };
    }
}
