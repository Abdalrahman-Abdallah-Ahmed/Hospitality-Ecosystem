# Research: Country Codes on All Phone Numbers

## What happens today

- `SenderRecognitionService` compares the sender's digits with the digits of the saved number.
  `201121212122` and `01121212122` differ, so the sender is unknown and the message is stored as
  `ignored`.
- `PhoneNumber::digits()` only removes formatting. Its own comment says a number typed without its
  country code "stays a different number".
- Only the reservation import completes local numbers (`PhoneNormalizer`, using
  `hotels.country_code`). When it cannot, it keeps the number as written and warns.
- Guests are saved from the guest screen, reservations, the Admin AI and the import. Users and
  hotels are saved from hotel screens, super admin screens, sign-up and pairing. Most use
  schema-derived validation, which accepts any text.

## R1. One normalizer

- **Decision**: Move `App\Support\Import\PhoneNormalizer` to `App\Support\PhoneNormalizer`.
  `normalize($raw, $country)` returns either the full number (`+201121212122`) or a
  `PhoneProblem`, never the number as written. A blank value returns neither.
- **Details**: Text with no digits ("unknown") is `unrecognized`, not blank. A number with `+` or
  `00` that is invalid is `unrecognized`, also at a hotel with no country (today it passes
  silently). A country code the library does not know counts as no country.
- **Rationale**: It already handles `00`, Arabic digits, and countries that keep the leading 0.
- **Rejected**: Replacing a leading 0 with `20`. Wrong for other countries.

## R2. Enforce on save, in the model

- **Decision**: A trait on `Guest`, `User` and `Hotel` runs in `saving`:

  | Number | Can be completed | Cannot |
  | --- | --- | --- |
  | Changed | Saved in full | `ValidationException` on that field |
  | Unchanged (same digits) | Completed | Left as it is |

- **Rationale**: Around ten entry points write phones. One place covers them all, and future ones
  (FR-001, SC-002). A `ValidationException` is already a 422 in the API and a refusal in AI tools.
- **Details**: The trait's hook runs before `Guest`'s own hook, so the identity hash is computed
  from the full number. In `saving`, `BelongsToHotel` has not yet set `hotel_id`, so the trait
  falls back to `TenantContext::currentHotelId()`.
- **Rejected**: Rules in each request class. AI tools, imports and services do not use them.
  An attribute cast: it cannot depend on `hotel_id` being set first.

## R3. Which country

- **Decision**: `Hotel::phoneCountry()`: the hotel's `country_code`, else its account's. Guests use
  their hotel, users their stored home hotel (`hotel_id`), and hotels themselves, including a
  country sent in the same request. No hotel means no country.
- **Rationale**: Matches the spec. Reading by id avoids `$user->hotel`, which `hotel_choice` can
  point at another hotel during a request.

## R4. Saved with `+`

- **Decision**: Save `+` and digits. Paired devices and inbound messages stay digits only.
- **Rationale**: A saved foreign number sent back by an edit form must be read as foreign.
  `4915123456789` without `+` would be read as an Egyptian number and refused. All comparisons
  already strip the `+`, so indexes and queries are unaffected.

## R5. Matching before saving

- **Decision**: `GuestIdentityService::findExistingGuest()` and `findForReservation()` complete the
  number with the hotel's country before comparing. `GuestRegistrar::register()` and
  `ReservationCreator::findOrCreateGuest()` first refuse a number that cannot be completed, so a
  bad number is not hidden by an email match.
- **Reservation guest lists**: `ReservationGuestSync` does the same per entry and reports the error
  on `guests.N.phone_number`. An entry that names a `guest_id` and repeats that guest's saved
  number is not checked, so an old number does not block editing a reservation.
- **Users**: the `unique` request rule compares text, so `01…` would pass it and then fail in the
  database. The `User` save hook checks for another user with the same digits and returns the
  normal "already taken" error, in English like every other built-in validation error. An unchanged old number is not completed if another user has it.

## R6. Finding a number

- **Exact lookups** (AI `findGuest`, AI list filters, pairing status): `lookupDigits($raw,
  $country)` gives the full number's digits, or the typed digits when it cannot be completed. It
  never errors.
- **List search** (`Filterable`, `Stay::scopeSearch`): the current `LIKE` stays. When the term looks
  like a phone number (only digits and phone punctuation, 7 or more digits), it also matches saved
  digits that contain (a) the typed digits without leading zeros, or (b) the completed number.
- **Rationale**: (a) works with no country, which super admin lists need, and also finds old
  records. (b) covers countries whose local prefix is not 0. This is display search only and is
  never used to decide who sent a message (FR-016).
- `filter[phone_number]` stays an exact match on the saved form.

## R7. Import

- **Decision**: A number that cannot be completed becomes empty, with the existing warning codes
  (`phone_country_unknown`, `phone_unrecognized`) and new wording: the guest is imported without
  it. The `no_phone` warning is not added on top. The existing "no phone, email or guest id" error
  still applies. The writer passes `+` numbers.
- **Consequence**: a full number without `+`, at a hotel with no country, is now also dropped with
  a warning. Setting the hotel's country fixes it.
- The import's match on old local numbers (`nationalDigits`) stays.

## R8. No migration

- **Decision**: No data conversion and no check constraint.
- **Rationale**: Test data only (spec assumption). A constraint would apply to every update of an
  old row, which breaks FR-009, and hotel hotlines are allowed.

## R9. Pairing

- **Decision**: `POST /api/pair` is unchanged: its number comes from WhatsApp. `GET
  /api/check-paired` uses `lookupDigits()`. Filling an empty profile phone after pairing is skipped
  when the number is not valid for the library.
- **Rationale**: Checked: the library calls `+5215512345678` (the form WhatsApp uses for some
  Mexican mobiles) invalid. The save rule must not make pairing fail.

## R10. Hotel numbers

- **Decision**: `phone` follows the rule, but 3 to 6 plain digits are accepted as typed.
  `whatsapp_number` follows the rule with no exception.
- **Sign-up**: the hotel is saved after the user, with errors keyed `phone`. A `FullPhoneNumber`
  rule in `RegisterUserRequest` reports them on `hotel.phone` and `hotel.whatsapp_number` instead.

## R11. Language of the errors

- **Finding**: The API does not set a language for normal requests. In `app/`, only
  `OrderPaymentController` calls `setLocale()`, so `__()` alone would always answer in English.
- **Decision**: `PhoneProblem::message()` passes the language to `__()`: the signed-in user's
  `preferredLocale()`; with no user, the request's preferred language out of `en` and `ar`; outside
  a request, English.
- **Rationale**: Keeps the change to these two messages.
- **Rejected**: Setting the language for every API request. It would change all other messages,
  which is a separate decision.
