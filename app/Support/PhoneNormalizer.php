<?php

namespace App\Support;

use App\Enums\PhoneProblem;
use App\Support\Import\Digits;
use Illuminate\Validation\ValidationException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Turns a phone number as a person typed it into the one form it is saved in:
 * "+" and the digits with the country code ("+201121212122"), using the
 * hotel's country for numbers written without one (spec 047). "0020 112 121
 * 2122", "+20 112 121 2122" and, at an Egyptian hotel, "01121212122" are one
 * number.
 *
 * Trunk prefixes differ by country (Italy keeps its leading 0), so this
 * parses with libphonenumber instead of swapping a leading 0 for a calling
 * code. A number it cannot complete is never returned as typed: the caller
 * gets the problem instead.
 */
class PhoneNormalizer
{
    /** A hotel's own hotline: a short number has no country code. */
    private const SHORT_NUMBER = '/^\d{3,6}$/';

    /** @var list<string>|null */
    private static ?array $regions = null;

    /**
     * @return array{phone: ?string, problem: ?PhoneProblem} both null for a blank value
     */
    public static function normalize(?string $raw, ?string $countryCode): array
    {
        $value = self::clean($raw);

        if ($value === '') {
            return ['phone' => null, 'problem' => null];
        }

        $digits = PhoneNumber::digits($value);

        if ($digits === null) {
            return ['phone' => null, 'problem' => PhoneProblem::UNRECOGNIZED];
        }

        // "00" is the international prefix in most of the world; read it as
        // "+" so the number parses without knowing the caller's region.
        $international = self::isInternational($value);
        if (! str_starts_with($value, '+') && str_starts_with($digits, '00')) {
            $value = '+'.substr($digits, 2);
        }

        $region = self::region($countryCode);

        if (! $international && $region === null) {
            return ['phone' => null, 'problem' => PhoneProblem::COUNTRY_UNKNOWN];
        }

        $e164 = self::e164($value, $international ? null : $region);

        return $e164 !== null
            ? ['phone' => $e164, 'problem' => null]
            : ['phone' => null, 'problem' => PhoneProblem::UNRECOGNIZED];
    }

    /**
     * The full number of a number that was typed ("+" and the digits), or a
     * ValidationException on `$field` saying why it cannot be: for code that
     * must refuse before it matches or saves (spec 047). Call it for a filled
     * number; a blank one has none.
     */
    public static function requireFull(?string $raw, ?string $country, string $field): string
    {
        $result = self::normalize($raw, $country);

        if ($result['problem'] !== null) {
            throw ValidationException::withMessages([$field => $result['problem']->message()]);
        }

        return (string) $result['phone'];
    }

    /**
     * The digits to look a person up by: the full number's when the typed one
     * can be completed, else what was typed. Never refuses, so a search or a
     * lookup that finds nobody just finds nobody.
     */
    public static function lookupDigits(?string $raw, ?string $countryCode): ?string
    {
        $phone = self::normalize($raw, $countryCode)['phone'];

        return $phone !== null ? PhoneNumber::digits($phone) : PhoneNumber::digits(self::clean($raw));
    }

    /** Whether the number says its own country: it starts with "+" or "00". */
    public static function isInternational(?string $raw): bool
    {
        $value = self::clean($raw);

        return str_starts_with($value, '+') || str_starts_with((string) PhoneNumber::digits($value), '00');
    }

    /** A 3 to 6 digit hotline, which only a hotel's contact phone may be. */
    public static function isShortNumber(?string $raw): bool
    {
        return preg_match(self::SHORT_NUMBER, self::clean($raw)) === 1;
    }

    /**
     * The number as staff at a hotel in `$countryCode` would type it without
     * the country code ("201001234567" → "01001234567" in Egypt), or null
     * when it is not a valid number of that country. Guests stored before
     * the import normalized phones may hold this form.
     */
    public static function nationalDigits(string $digits, ?string $countryCode): ?string
    {
        if (! $countryCode) {
            return null;
        }

        try {
            $util = PhoneNumberUtil::getInstance();
            $number = $util->parse('+'.$digits);
        } catch (NumberParseException) {
            return null;
        }

        if (! $util->isValidNumber($number) || $util->getRegionCodeForNumber($number) !== strtoupper($countryCode)) {
            return null;
        }

        $national = PhoneNumber::digits($util->format($number, PhoneNumberFormat::NATIONAL));

        return $national !== $digits ? $national : null;
    }

    /** The typed text, trimmed and with Arabic digits read as ASCII. */
    private static function clean(?string $raw): string
    {
        return trim(Digits::ascii((string) $raw));
    }

    /** The country as the library knows it, or null: an unknown code is no country. */
    private static function region(?string $countryCode): ?string
    {
        $region = strtoupper(trim((string) $countryCode));

        self::$regions ??= PhoneNumberUtil::getInstance()->getSupportedRegions();

        return in_array($region, self::$regions, true) ? $region : null;
    }

    private static function e164(string $value, ?string $region): ?string
    {
        try {
            $util = PhoneNumberUtil::getInstance();
            $number = $util->parse($value, $region);
        } catch (NumberParseException) {
            return null;
        }

        return $util->isValidNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : null;
    }
}
