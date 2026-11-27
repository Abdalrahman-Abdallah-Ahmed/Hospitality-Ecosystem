<?php

namespace App\Enums;

/** The setup presets (spec 033); their contents are in PresetCatalog. */
enum PropertyPreset: string
{
    case SMALL_HOTEL = 'small_hotel';
    case CITY_HOTEL = 'city_hotel';
    case RESORT = 'resort';
    case HOSTEL = 'hostel';
    case SERVICED_APARTMENTS = 'serviced_apartments';
    case CAMP = 'camp';
}
