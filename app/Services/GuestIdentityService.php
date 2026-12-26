<?php

namespace App\Services;

use App\Models\Guest;
use App\Models\Hotel;
use App\Support\PhoneNormalizer;
use App\Support\PhoneNumber;
use Illuminate\Validation\ValidationException;

/**
 * Conservative, exact-match guest identity resolution: the same email, or
 * the same phone number, is treated as strong evidence of the same person.
 * Fuzzy matching (names, partial phones, ...) is deliberately out of scope
 * — a false-positive match silently fuses two strangers' histories, which
 * is worse than missing a real match.
 */
class GuestIdentityService
{
    /**
     * A normalised, hashed fingerprint for a guest record. Email takes
     * priority because it stays stable across channels; phone-first matching
     * compares normalized digits directly. Returns null when
     * there's nothing usable to fingerprint.
     *
     * An address the guest typed in chat is not used: nobody checked it is
     * theirs, and matching on it would give them the reservations of whoever
     * it belongs to (spec 048, research R11).
     */
    public function computeIdentityHash(Guest $guest): ?string
    {
        if (! $guest->email_from_chat && ($email = static::normalizeEmail($guest->email))) {
            return 'email:'.hash('sha256', $email);
        }

        if ($phone = PhoneNumber::digits($guest->phone_number)) {
            return 'phone:'.hash('sha256', $phone);
        }

        return null;
    }

    /**
     * An existing guest at this hotel with the exact identity-hash match.
     * Soft-deleted profiles remain eligible for restoration by registration flows,
     * but a live match always wins: restoring a trashed one beside it would
     * recreate the duplicate the match exists to prevent.
     */
    public function findExistingGuest(string $hotelId, ?string $email, ?string $phoneNumber): ?Guest
    {
        $hash = $this->computeIdentityHash(new Guest(['email' => $email, 'phone_number' => $this->fullDigits($hotelId, $phoneNumber)]));

        if (! $hash) {
            return null;
        }

        return Guest::withTrashed()
            ->where('hotel_id', $hotelId)
            ->where('identity_hash', $hash)
            ->orderByRaw('deleted_at is not null')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * Resolves reservation party members by phone first, then by a unique
     * live same-hotel email match. Phone matches may be restored.
     *
     * @throws ValidationException when the supplied contacts conflict or the
     *                             email identifies more than one live profile
     */
    public function findForReservation(string $hotelId, ?string $email, ?string $phoneNumber): ?Guest
    {
        $phone = $this->fullDigits($hotelId, $phoneNumber);
        $phoneMatch = $phone ? Guest::withTrashed()
            ->where('hotel_id', $hotelId)
            ->whereRaw(PhoneNumber::DIGITS_SQL.' = ?', [$phone])
            ->first() : null;

        $normalizedEmail = static::normalizeEmail($email);
        $emailMatches = $normalizedEmail ? Guest::query()
            ->where('hotel_id', $hotelId)
            ->where('identity_hash', 'email:'.hash('sha256', $normalizedEmail))
            ->get() : collect();

        if ($phoneMatch && $emailMatches->isNotEmpty() && ! $emailMatches->contains('id', $phoneMatch->id)) {
            throw ValidationException::withMessages(['guests' => __('The supplied phone number and email identify different guests.')]);
        }

        if ($phoneMatch) {
            return $phoneMatch;
        }

        if ($emailMatches->count() > 1) {
            throw ValidationException::withMessages(['guests' => __('The supplied email matches more than one guest at this hotel.')]);
        }

        return $emailMatches->first();
    }

    /**
     * The digits a number is saved as at this hotel: the number completed with
     * the hotel's country when it can be, else what was typed, so a person
     * typed "01121212122" is found under "+201121212122" (spec 047).
     */
    private function fullDigits(string $hotelId, ?string $phoneNumber): ?string
    {
        if (blank($phoneNumber)) {
            return null;
        }

        $country = PhoneNormalizer::isInternational($phoneNumber) ? null : Hotel::phoneCountryFor($hotelId);

        return PhoneNormalizer::lookupDigits($phoneNumber, $country);
    }

    public static function normalizeEmail(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));

        return $email !== '' ? $email : null;
    }
}
