<?php

namespace App\Support;

/**
 * A daily window between two "H:i" times, which may cross midnight
 * (22:00–07:00). Equal start and end is no window at all. Shared by
 * proactive quiet hours, users' quiet hours and staff working hours.
 */
final class TimeWindow
{
    public static function contains(string $start, string $end, string $time): bool
    {
        if ($start === $end) {
            return false;
        }

        return $start < $end
            ? $time >= $start && $time < $end
            : $time >= $start || $time < $end;
    }
}
