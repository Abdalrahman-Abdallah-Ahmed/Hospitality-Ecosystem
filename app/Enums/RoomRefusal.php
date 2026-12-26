<?php

namespace App\Enums;

use App\Support\Localization\Locale;

/**
 * Why a reservation cannot have the rooms asked for, when a client acts on the
 * reason (spec 053, R3): `reasons.{field}.code`, sent with the facts its
 * sentence is made of, so nobody reads them out of the text.
 */
enum RoomRefusal: string
{
    case ROOM_BOOKED = 'room_booked';
    case ROOM_CHECKED_IN = 'room_checked_in';
    case ROOM_JUST_TAKEN = 'room_just_taken';
    case PARTY_TOO_LARGE = 'party_too_large';

    /**
     * These sentences stay in English until the dashboard reads the codes:
     * today it looks for the English words. Then make this null, the language
     * of the request; the Arabic is ready in lang/ar.json.
     */
    public const LANGUAGE = Locale::DEFAULT;

    /**
     * @param  array<string, string|int|null>  $facts
     */
    public function text(array $facts = [], ?string $locale = self::LANGUAGE): string
    {
        return match ($this) {
            self::ROOM_BOOKED => __('Room :room_number is booked for :reservation_code on overlapping nights.', $facts, $locale),
            self::ROOM_CHECKED_IN => __('Room :room_number is checked in; move the guest with the room-move action.', $facts, $locale),
            self::ROOM_JUST_TAKEN => __('A room on this booking was just taken by another reservation for overlapping nights. Reload and choose another room.', $facts, $locale),
            self::PARTY_TOO_LARGE => __('The party (:adults adults, :children children) is larger than the booked rooms hold (:max_occupancy guests, :adult_capacity adults). Add rooms, or send capacity_override to save it anyway.', $facts, $locale),
        };
    }
}
