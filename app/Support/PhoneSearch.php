<?php

namespace App\Support;

use App\Models\Hotel;
use App\Support\Import\Digits;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * The phone part of a list search (spec 047, research R6): a number typed the
 * way staff write it ("01121212122") finds the one saved with its country
 * code ("+201121212122").
 *
 * Display search only: it matches saved digits that *contain* what was typed,
 * so it must never decide who a WhatsApp sender is (FR-016). That stays an
 * exact match on the full number.
 */
class PhoneSearch
{
    /**
     * Adds "or the phone matches" to a query that is already inside an OR
     * group. Does nothing for a term that is not a phone number.
     */
    public static function orMatching(Builder $query, ?string $term): void
    {
        foreach (self::patterns((string) $term) as $digits) {
            $query->orWhereRaw(PhoneNumber::DIGITS_SQL.' like ?', ['%'.$digits.'%']);
        }
    }

    /**
     * @return list<string> digits a saved number may contain
     */
    private static function patterns(string $term): array
    {
        $term = trim(Digits::ascii($term));

        if ($term === '' || preg_match('/^[+\d\s().\-]+$/', $term) !== 1) {
            return [];
        }

        $typed = (string) PhoneNumber::digits($term);

        // A fragment is left to the ordinary substring search, with no country lookup.
        if (strlen($typed) < PhoneNumber::MIN_DIGITS) {
            return [];
        }

        $country = PhoneNormalizer::isInternational($term) ? null : Hotel::phoneCountryFor(TenantContext::currentHotelId());
        $patterns = [
            // Without its leading zeros, which a country code replaces.
            ltrim($typed, '0'),
            (string) PhoneNormalizer::lookupDigits($term, $country),
        ];

        return array_values(array_unique(array_filter($patterns, fn (string $digits) => strlen($digits) >= PhoneNumber::MIN_DIGITS)));
    }
}
