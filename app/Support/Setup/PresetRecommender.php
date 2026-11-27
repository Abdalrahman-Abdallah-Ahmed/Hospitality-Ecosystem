<?php

namespace App\Support\Setup;

use App\Enums\PropertyFacility;
use App\Enums\PropertyPreset;
use App\Enums\PropertySize;
use App\Enums\PropertyType;

/**
 * Picks a preset from the setup answers (spec 033, Detection rules): the
 * rules are tried in order and the first that matches wins.
 *
 * The client shows the reason by translating `rule` (English and Arabic);
 * `reason` is an English fallback only.
 */
class PresetRecommender
{
    /** Two leisure facilities make a hotel a resort. */
    private const LEISURE_FACILITIES = 2;

    /**
     * @param  list<PropertyFacility>  $facilities
     * @return array{preset: PropertyPreset, rule: string, reason: string}
     */
    public function recommend(PropertyType $type, ?PropertySize $size = null, array $facilities = []): array
    {
        return match (true) {
            $type === PropertyType::HOSTEL => self::result(PropertyPreset::HOSTEL, 'hostel', 'Recommended because you run a hostel.'),
            $type === PropertyType::APARTMENTS => self::result(PropertyPreset::SERVICED_APARTMENTS, 'apartments', 'Recommended because you run serviced apartments.'),
            $type === PropertyType::CAMP => self::result(PropertyPreset::CAMP, 'camp', 'Recommended because you run a camp.'),
            $type === PropertyType::RESORT => self::result(PropertyPreset::RESORT, 'resort', 'Recommended because you run a resort.'),
            $type === PropertyType::HOTEL && count(array_unique($facilities, SORT_REGULAR)) >= self::LEISURE_FACILITIES => self::result(PropertyPreset::RESORT, 'hotel_leisure', 'Recommended because you offer several leisure facilities.'),
            $type === PropertyType::BNB => self::result(PropertyPreset::SMALL_HOTEL, 'bnb', 'Recommended because you run a B&B or guesthouse.'),
            $type === PropertyType::HOTEL && $size === PropertySize::UP_TO_20 => self::result(PropertyPreset::SMALL_HOTEL, 'hotel_small', 'Recommended because you have up to 20 rooms.'),
            default => self::result(PropertyPreset::CITY_HOTEL, 'default', 'Recommended for a city or business hotel.'),
        };
    }

    /**
     * @return array{preset: PropertyPreset, rule: string, reason: string}
     */
    private static function result(PropertyPreset $preset, string $rule, string $reason): array
    {
        return ['preset' => $preset, 'rule' => $rule, 'reason' => $reason];
    }
}
