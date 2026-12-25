<?php

namespace App\Enums;

/**
 * What was sold, as far as the hotel's totals care. A fixed list for every
 * hotel (spec 049).
 *
 * Anything a hotel offers as an activity, spa and transfers included, is
 * ACTIVITIES, so a massage counts in one place whether it was booked or not.
 */
enum SaleCategory: string
{
    case ACTIVITIES = 'activities';     // whatever the hotel offers as an activity
    case FOOD_DRINKS = 'food_drinks';   // everyday restaurant, bar and room service
    case OTHER = 'other';               // shop, laundry and the rest

    /**
     * Every value, as a person would read them in a message.
     */
    public static function list(): string
    {
        return implode(', ', array_column(self::cases(), 'value'));
    }
}
