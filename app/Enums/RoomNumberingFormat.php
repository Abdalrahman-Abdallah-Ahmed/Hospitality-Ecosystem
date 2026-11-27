<?php

namespace App\Enums;

/** How the setup wizard numbers the rooms it creates (spec 033). */
enum RoomNumberingFormat: string
{
    case AUTOMATIC = 'automatic';
    case SEQUENCE = 'sequence';
    case BY_FLOOR = 'by_floor';
    case TYPE_PREFIX = 'type_prefix';
    case BUILDING_BLOCK = 'building_block';
}
