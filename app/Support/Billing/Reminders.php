<?php

namespace App\Support\Billing;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Remind N days before a deadline, once each" (spec 034 trial reminders,
 * spec 036 grace and suspension reminders). Only the closest reminder that is
 * due is sent: a deadline first seen 20 hours ahead gets the 1-day reminder,
 * and the longer ones are recorded as passed.
 */
class Reminders
{
    /**
     * Rows whose deadline is ahead, but within the longest reminder.
     *
     * @param  list<int>  $days
     */
    public static function within(Builder $query, string $column, array $days, CarbonInterface $now): Builder
    {
        return $query->where($column, '>', $now)->where($column, '<=', $now->copy()->addDays(max($days)));
    }

    /**
     * The reminder due for $deadline, and the keys to record as sent: the first
     * key is the one being sent, the others the longer ones it replaces.
     *
     * @param  list<int>  $days
     * @return array{0: int, 1: list<string>} the day count due, and the keys
     */
    public static function due(array $days, CarbonInterface $deadline, CarbonInterface $now, string $prefix = ''): array
    {
        sort($days);
        $left = $now->diffInSeconds($deadline) / 86400;
        $due = collect($days)->first(fn (int $day) => $left <= $day);
        $keys = array_map(
            fn (int $day) => $prefix === '' ? "{$day}d" : "{$prefix}_{$day}d",
            array_values(array_filter($days, fn (int $day) => $day >= $due)),
        );

        return [$due, $keys];
    }
}
