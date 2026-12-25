<?php

namespace App\Enums;

/**
 * What was sold, as far as the hotel's totals care. A fixed list for every
 * hotel (spec 049).
 */
enum SaleCategory: string
{
    case ACTIVITIES = 'activities';
    case SPA = 'spa';
    case RESTAURANT = 'restaurant';
    case BAR = 'bar';
    case ROOM_SERVICE = 'room_service';
    case SHOP = 'shop';
    case TRANSPORT = 'transport';
    case LAUNDRY = 'laundry';
    case OTHER = 'other';

    /**
     * Every value, as a person would read them in a message.
     */
    public static function list(): string
    {
        return implode(', ', array_column(self::cases(), 'value'));
    }
}
