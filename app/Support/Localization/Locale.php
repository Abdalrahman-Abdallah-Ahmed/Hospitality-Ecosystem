<?php

namespace App\Support\Localization;

use App\Models\Guest;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\User;
use App\Support\Settings\AccountSettings;
use App\Support\Settings\HotelSettings;
use Closure;

/**
 * The languages the system speaks (spec 053), listed once.
 *
 * DEFAULT is a constant on purpose: app()->setLocale() also rewrites
 * `config('app.locale')`, so reading that as a fallback would hand one
 * request's language to whatever asks next.
 */
class Locale
{
    public const SUPPORTED = ['en', 'ar'];

    public const DEFAULT = 'en';

    /** The language of a request, from its X-Locale header. */
    public static function fromHeader(?string $header): string
    {
        $locale = strtolower(trim((string) $header));

        return in_array($locale, self::SUPPORTED, true) ? $locale : self::DEFAULT;
    }

    /** Whether the current language reads right to left. */
    public static function isRtl(): bool
    {
        return app()->getLocale() === 'ar';
    }

    /** The language's English name, as an AI agent's instructions say it. */
    public static function englishName(string $locale): string
    {
        return $locale === 'ar' ? 'Arabic' : 'English';
    }

    /** The hotel's default language: what is saved for its whole team to read. */
    public static function forHotel(Hotel $hotel): string
    {
        return (string) HotelSettings::for($hotel)->get('general.language');
    }

    /** The account's default language: what is saved on its orders. */
    public static function forAccount(HotelGroup $account): string
    {
        return (string) AccountSettings::for($account)->get('general.language');
    }

    /** A guest's messages follow the guest, never the request (FR-022). */
    public static function forGuest(Guest $guest): string
    {
        return $guest->preferred_language === 'ar' ? 'ar' : self::DEFAULT;
    }

    /** Whoever a WhatsApp reply goes to: a guest, a staff member, or a number nobody knows. */
    public static function forRecipient(Guest|User|null $recipient): string
    {
        return match (true) {
            $recipient instanceof Guest => self::forGuest($recipient),
            $recipient instanceof User => $recipient->preferredLocale(),
            default => self::DEFAULT,
        };
    }

    /**
     * Runs the callback in another language, then restores the current one,
     * after an exception too.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function as(string $locale, Closure $callback): mixed
    {
        $previous = app()->getLocale();
        app()->setLocale($locale);

        try {
            return $callback();
        } finally {
            app()->setLocale($previous);
        }
    }
}
