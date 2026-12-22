<?php

namespace App\Support;

/**
 * The one form phone numbers are compared in: digits only, country code
 * included, no "+" — exactly what Meta's WhatsApp webhook sends. So
 * "+20 115 179 3758", "20-115-179-3758" and "201151793758" are one number.
 *
 * Since spec 047 a guest, user or hotel number is also *saved* with its
 * country code ("+201151793758"): PhoneNormalizer completes or refuses what
 * was typed, so a saved number always has these digits. This class only
 * strips formatting; it does not complete a number typed without its country
 * code ("01151793758" is a different number here) and it is not E.164 parsing.
 */
class PhoneNumber
{
    /** The shortest full international numbers in use. */
    public const MIN_DIGITS = 7;

    /** E.164's ceiling for a full number, country code included. */
    public const MAX_DIGITS = 15;

    /**
     * The SQL form of digits(), for comparing a `phone_number` column that
     * holds whatever was typed. Must stay byte-for-byte identical to the
     * expression indexes in the add_phone_digit_indexes migration, or
     * Postgres will not use them.
     */
    public const DIGITS_SQL = "regexp_replace(phone_number, '[^0-9]', '', 'g')";

    public static function digits(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return $digits !== '' ? $digits : null;
    }
}
