<?php

namespace App\Enums;

use Illuminate\Contracts\Translation\HasLocalePreference;

/**
 * Why a typed phone number could not be saved in full (spec 047). The values
 * are also the import's warning codes, so they stay as they were.
 */
enum PhoneProblem: string
{
    /** A local number, and neither the hotel nor its account has a country. */
    case COUNTRY_UNKNOWN = 'phone_country_unknown';

    /** Not a valid number, even read with the hotel's country. */
    case UNRECOGNIZED = 'phone_unrecognized';

    /**
     * The text for staff. The API never sets a language for ordinary requests,
     * so it is chosen here: the signed-in user's, else the browser's, else
     * English (spec 047, research R11).
     */
    public function message(?string $locale = null): string
    {
        return __('phone.'.$this->value, [], $locale ?? self::requestLocale());
    }

    private static function requestLocale(): string
    {
        $supported = ['en', 'ar'];
        $user = request()->user();

        if ($user instanceof HasLocalePreference && in_array($locale = $user->preferredLocale(), $supported, true)) {
            return $locale;
        }

        return request()->getPreferredLanguage($supported) ?? 'en';
    }
}
