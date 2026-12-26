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
    case ROOMS = 'rooms';               // a reservation payment, never typed (spec 051)

    /** Why nobody may type `rooms`. */
    public static function roomsRefusal(): string
    {
        return __('Record room payments on the reservation, with Mark as paid.');
    }

    /**
     * The categories a person may choose, by hand or in an import.
     *
     * @return list<self>
     */
    public static function typed(): array
    {
        return [self::ACTIVITIES, self::FOOD_DRINKS, self::OTHER];
    }

    /**
     * Every value a person may write, as they would read them in a message.
     */
    public static function list(): string
    {
        return implode(', ', array_column(self::typed(), 'value'));
    }
}
