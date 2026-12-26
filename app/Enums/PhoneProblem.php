<?php

namespace App\Enums;

use App\Support\Localization\Locale;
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
     * The text for staff: in the language of the screen (X-Locale, spec 053).
     * Without it, the signed-in user's, else the browser's, else English
     * (spec 047, research R11).
     */
    public function message(?string $locale = null): string
    {
        return __('phone.'.$this->value, [], $locale ?? self::requestLocale());
    }

    private static function requestLocale(): string
    {
        if (request()->hasHeader('X-Locale')) {
            return app()->getLocale();
        }

        $supported = Locale::SUPPORTED;
        $user = request()->user();

        if ($user instanceof HasLocalePreference && in_array($locale = $user->preferredLocale(), $supported, true)) {
            return $locale;
        }

        return request()->getPreferredLanguage($supported) ?? Locale::DEFAULT;
    }
}
