---

description: "Task list for country codes on all phone numbers"
---

# Tasks: Country Codes on All Phone Numbers

**Input**: Design documents from `specs/047-phone-country-codes/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/](contracts/), [quickstart.md](quickstart.md)

**Tests**: Required by the constitution (Principle VIII). Within a story, write them first and see them fail.

**Organization**: One phase per user story, in spec order. Two parts are done earlier than their story, because the app would break or create duplicates without them:

- The import (FR-011, story 3) is in Phase 2: its writer saves guests, so it must stop passing incomplete numbers before the save rule exists.
- Duplicate matching for guests (FR-013, story 4) is in Phase 3: once numbers are completed on save, a local number that is not completed before matching creates a second guest.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different files, no dependency on an unfinished task
- **[Story]**: the user story in spec.md

Rules for every task: keep the hotel filter in every query, do not edit `PhoneNumber::DIGITS_SQL`, run one test run at a time, and never loosen the rule or an invariant test to make a test pass. When an old test fails only because its hotel has no country, set `country_code` to `EG` or write the number with `+`.

---

## Phase 1: Setup

- [X] T001 Create branch `047-phone-country-codes` from `main`, start Postgres with `docker compose -f .postgres/compose.yaml up -d`, and run `composer test` to confirm a green baseline

---

## Phase 2: Foundational (blocks every story)

- [X] T002 [P] Create `app/Enums/PhoneProblem.php`: `COUNTRY_UNKNOWN = 'phone_country_unknown'`, `UNRECOGNIZED = 'phone_unrecognized'`, and `message()` reading `lang/{en,ar}/phone.php`. Pass the language explicitly, because the API never sets one (research R11): the signed-in user's `preferredLocale()`, else the request's preferred language of `en` and `ar`, else English
- [X] T003 [P] Create `lang/en/phone.php` with the two texts in `contracts/api.md`, and `lang/ar/phone.php` with their Arabic translations
- [X] T004 [P] Update the `PhoneNormalizer` cases in `tests/Feature/ImportExport/ReservationImportNormalizationTest.php` to the new result: every row of "Reading a typed number" in `data-model.md`, plus text with no digits, an invalid `+` number with no country, an unknown country code (`XX`), a lower-case country code, and `lookupDigits()` for a number that can and cannot be completed
- [X] T005 Move `app/Support/Import/PhoneNormalizer.php` to `app/Support/PhoneNormalizer.php` and make it strict (research R1). `normalize($raw, $country)` returns the full number with `+`, or a `PhoneProblem`, or neither for a blank value; never the number as written. Add `lookupDigits($raw, $country)`: the full number's digits, else the typed digits, else null. Keep `nationalDigits()`. Delete the old class
- [X] T006 [P] Add `phoneCountry(): ?string` to `app/Models/Hotel.php`: `country_code`, else the account's `country_code`, read by query so no relation is cached on the instance
- [X] T007 Switch the import to the new class: in `app/Support/Import/Reservations/RowNormalizer.php` use `phoneCountry()`, keep the guest's phone as digits for matching, set it to null on a problem, and warn that the guest is imported without the number and why; point `ImportWarning.php` at the enum values; stop `RowValidator.php` adding `no_phone` when a phone problem was already reported; use `phoneCountry()` in `ReservationImportResolver.php`; save `+` and the digits in `ReservationImportWriter.php` (create and `fillEmpty`)
- [X] T008 Add import tests to `tests/Feature/ImportExport/ReservationImportGuestMatchingTest.php`: a bad phone with an email imports with no phone and exactly one phone warning naming the row; a bad phone alone fails the row; a local number is saved as `+20…`; the account's country is used when the hotel has none; with no country at all, `201121212122` is dropped with a warning and `+201121212122` is kept. Run the ImportExport folder and update old tests that expect "kept as written"
- [X] T009 [P] Update the class comment of `app/Support/PhoneNumber.php`: saved numbers are full, and completing them is the normalizer's job
- [X] T010 Write phone numbers with `+` in `database/seeders/AccessLevelSeeder.php`, `GuestReservationSeeder.php`, `PlatformSeeder.php` and `HospitalitySeeder.php`, because seeders run without model events. In `PlatformSeeder.php`, pass the configured super admin phone (`config('seeding')`) through the normalizer with no country, and fail with its message when it is not a full number. Leave WhatsApp device numbers as digits. Make `whatsapp_number` and `phone` valid full numbers in `database/factories/HotelFactory.php`

**Checkpoint**: the ImportExport folder is green. No behaviour outside the import has changed.

---

## Phase 3: User Story 1 - A guest saved with a local number is recognised on WhatsApp (P1) 🎯 MVP

**Goal**: A guest typed as `01121212122` is saved as `+201121212122` and answered on WhatsApp (FR-001 to FR-004, FR-006, FR-012, FR-013 for guests).

**Independent Test**: Create the guest at a hotel in Egypt, post an inbound message from `201121212122`, and confirm the turn is handled as that guest's.

### Tests (write first, see them fail)

- [X] T011 [P] [US1] Create `tests/Feature/Concierge/GuestPhoneNumberTest.php`: create a guest through `POST /api/guest` with `01121212122`, post a webhook message from `201121212122`, and expect it queued for that guest and not `ignored`; each accepted form is saved as `+201121212122` and gives one guest; `+49 1512 3456789` is saved as `+4915123456789`; changing a guest's phone to a local number completes it; the identity hash matches the full number; the account's country is used when the hotel has none; a message from an unknown number is still `ignored`
- [X] T012 [P] [US1] Add to `tests/Feature/Invariants/TenantIsolationTest.php`: adding a guest with a local number never returns or changes another hotel's guest holding the same full number

### Implementation

- [X] T013 [US1] Create the trait `app/Models/Concerns/SavesFullPhoneNumbers.php`, hooked on `saving` from its boot method. The model lists its phone columns and gives its country. For each column: blank becomes null; a completed number replaces the typed one; a problem on a changed number throws `ValidationException` keyed by the column; a problem on an unchanged number (same digits as the original) leaves it. Read the country only when the number does not start with `+` or `00`, and skip a number that is unchanged and already full
- [X] T014 [US1] Use the trait in `app/Models/Guest.php` for `phone_number`, with the country of `hotel_id`, or of `TenantContext::currentHotelId()` when `hotel_id` is not set yet. Confirm it runs before the identity hash hook
- [X] T015 [US1] In `app/Services/GuestIdentityService.php`, complete the number with the hotel's country in `findExistingGuest()` and `findForReservation()` before matching

**Checkpoint**: the reported bug is fixed for guests. Run the Concierge folder.

---

## Phase 4: User Story 2 - A number that cannot be completed is refused with a clear reason (P1)

**Goal**: Nothing incomplete is saved, and staff learn what to type (FR-005, FR-009, FR-010).

**Independent Test**: Save a guest with `0112121`, and with `01121212122` at a hotel with no country. Both give `422` on `phone_number` with different messages.

### Tests (write first, see them fail)

- [X] T016 [P] [US2] Add to `tests/Feature/Concierge/GuestPhoneNumberTest.php`: both refusals, in English for a user whose language is English and in Arabic for one whose language is Arabic, and no guest left behind; the full number accepted at a hotel with no country; an empty phone accepted; a bad number refused even when the email matches an existing guest; a guest holding an old `0112121` can still have the name edited, with and without the phone sent back, and still gets contact times stamped; an old `01121212122` is completed when the guest is saved again

### Implementation

- [X] T017 [US2] In `app/Services/Guests/GuestRegistrar.php` `register()`, complete or refuse the number before any matching, so an email match cannot hide a bad number
- [X] T018 [US2] Run the Concierge folder and fix old tests that use a local or bare number at a hotel with no country

**Checkpoint**: stories 1 and 2 work together. This is the smallest safe release for the guest screen.

---

## Phase 5: User Story 3 - The rule holds everywhere a phone number enters the system (P2)

**Goal**: Reservations, the Admin AI, users, hotels and sign-up follow the same rule (FR-007, FR-008, FR-013 for users).

**Independent Test**: Enter `01121212122` through each entry point and find `+201121212122` saved every time.

### Tests (write first, see them fail)

- [X] T019 [P] [US3] Add to `tests/Feature/Reservations/ReservationGuestsTest.php`: create and update with a local number; a bad second guest gives `422` on `guests.1.phone_number` and leaves no reservation or guest; two forms of one number in one list are the same guest; an entry with `guest_id` and that guest's old saved number is accepted
- [X] T020 [P] [US3] Add to `tests/Feature/AiPlatform/AdminCreateToolsTest.php` and `AdminWriteToolsTest.php`, and to `tests/Feature/Reservations/CreateReservationToolTest.php`: the behaviour in `contracts/ai-tools.md` for create guest, update guest, create reservation (`guest_phone` and `guests`) and update reservation, including that a refusal saves nothing and "unknown" is refused
- [X] T021 [P] [US3] Create `tests/Feature/Core/UserPhoneNumberTest.php`: a local number is completed on create and update; a number another user holds in any form gives `422` already taken, not a server error; an unchanged old number whose full form is taken by another user does not block the save; an admin with a local profile number is recognised on WhatsApp; an admin working in hotel B who edits their own profile gets the country of their home hotel A
- [X] T022 [P] [US3] Add to `tests/Feature/Core/HotelControllerTest.php` and create `tests/Feature/Core/RegisterHotelPhoneTest.php`: `phone` accepts `0221234567` (saved `+20221234567`) and `16123` as typed; `whatsapp_number` refuses `16123`; a country sent in the same request is used; sign-up errors are on `hotel.phone` and `hotel.whatsapp_number`, in Arabic when `Accept-Language` is `ar`, and nothing is created
- [X] T023 [P] [US3] Add to `tests/Feature/Superadmin/UserAdministrationTest.php` and `HotelAdministrationTest.php`: create and update complete the number with the target hotel's country, and the audit record holds the full number; a user with no hotel needs the full number
- [X] T024 [P] [US3] Add to `tests/Feature/Concierge/WhatsAppDeviceTest.php`: pairing a number the library calls invalid (`5215512345678`) succeeds and leaves the profile phone empty

### Implementation

- [X] T025 [US3] In `app/Support/Reservations/ReservationGuestSync.php`, complete or refuse each entry's number with the reservation hotel's country before `findGuest()` and `contactMatches()`, keyed `guests.N.phone_number`. Skip an entry that names a `guest_id` and repeats that guest's saved digits
- [X] T026 [US3] In `app/Support/Reservations/ReservationCreator.php` `findOrCreateGuest()`, complete or refuse the number before matching, and correct its comment
- [X] T027 [P] [US3] Update `app/Ai/Tools/CreateGuestTool.php` and `UpdateGuestTool.php`: answers show the saved number; phone descriptions follow `contracts/ai-tools.md`
- [X] T028 [US3] Update `app/Ai/Tools/CreateReservationTool.php` and `UpdateReservationTool.php`: refuse through the shared rule in the "Not done" form, still refuse a missing `guest_phone`, drop `MIN_PHONE_DIGITS` if nothing uses it, and update the phone descriptions
- [X] T029 [US3] Use the trait in `app/Models/User.php` with the country of the stored `hotel_id`, never `$user->hotel`. When the number changed, refuse one whose digits another user holds with the normal "already taken" error, checked across all hotels. When it did not change and another user has the full form, leave it as it is
- [X] T030 [US3] In `app/Http/Controllers/Concierge/WhatsAppController.php` `fillEmptyProfilePhone()`, skip the fill when the normalizer reports a problem
- [X] T031 [US3] Use the trait in `app/Models/Hotel.php` for `phone` (3 to 6 plain digits allowed as typed) and `whatsapp_number` (no exception), with `phoneCountry()`
- [X] T032 [US3] Create `app/Rules/FullPhoneNumber.php` (country, and whether short numbers are allowed) and use it in `app/Http/Requests/RegisterUserRequest.php` for `hotel.phone` and `hotel.whatsapp_number`, with `hotel.country_code`. Share the short number check with the trait
- [X] T033 [US3] Run the Reservations, AiPlatform, Core and Superadmin folders, one at a time, and fix old tests that use a local, bare or invalid number (about 16 invalid ones, some in `tests/Pest.php`)

**Checkpoint**: no entry point saves an incomplete number.

---

## Phase 6: User Story 4 - The same number is the same person, however it is typed (P2)

**Goal**: Staff and the AI find a person by local or full number (FR-014, FR-015, FR-016, FR-018).

**Independent Test**: With a guest saved as `+201121212122`, search `01121212122` in each list and ask the AI tools for them.

### Tests (write first, see them fail)

- [X] T034 [P] [US4] Create `tests/Feature/Core/PhoneSearchTest.php`: guests, users and stays are found by `01121212122`, `+20 112 121 2122`, `0020 112 121 2122` and `201121212122`; the super admin user list finds a local number with no country; a partial number and a name search work as before; a guest of another hotel is never returned; an export with the same search holds the same guests
- [X] T035 [P] [US4] Add to `tests/Feature/AiPlatform/AdminReadToolsTest.php`: get guest, guests, bookings and reservations find the guest by local and full number, and never another hotel's
- [X] T036 [P] [US4] Add to `tests/Feature/Concierge/WhatsAppDeviceTest.php` that `GET /api/check-paired` finds a device and a user by local number, and to `SenderRecognitionServiceTest.php` that a sender whose number only ends with the same digits is not matched

### Implementation

- [X] T037 [US4] Add one search condition for phone columns, used by `app/Models/Concerns/Filterable.php` (`scopeSearchColumns`, on `phone_number`) and `app/Models/Stay.php` (`scopeSearch`), as in research R6: keep the current `LIKE`; when the term holds only digits and phone punctuation and has 7 or more digits, also match saved digits containing the typed digits without leading zeros, or the number completed with the current hotel's country. Bind every value
- [X] T038 [P] [US4] Use `lookupDigits()` with the hotel's country in `findGuest()` in `app/Ai/Tools/Admin/Concerns/AdminToolSupport.php`, and in `app/Ai/Tools/GetGuestsTool.php`, `GetBookingsTool.php` and `GetReservationsTool.php`
- [X] T039 [P] [US4] In `app/Http/Requests/CheckPairedRequest.php`, use `lookupDigits()` with the current hotel's country, keeping the 7 to 15 digit rule. Leave `WhatsAppDevicePairRequest.php` as it is

**Checkpoint**: all four stories work. Run the Core, AiPlatform and Concierge folders.

---

## Phase 7: Polish and cross-cutting

- [X] T040 [P] Update `docs/guest-api-documentation.md`, `docs/reservations-api-documentation.md` (guest entries and the import warning table), `docs/user-management-api-documentation.md`, `docs/hotel-api-documentation.md`, `docs/superadmin-accounts-api-documentation.md`, `docs/register-api-update.md` and `docs/whatsapp-device-api-documentation.md` (a local number now works in check-paired) from `contracts/api.md`
- [X] T041 [P] Write `docs/latest-changes-<date>.md` for the day of the work, adding a section if the file exists: breaking changes first, then what the frontend must change, including the guest picker that filters in the browser
- [X] T042 [P] Add one line to the Conventions in `CLAUDE.md`: phone numbers are saved only through `SavesFullPhoneNumbers`, and looked up with `PhoneNormalizer::lookupDigits()`
- [X] T043 Run the `/simplify` skill on the changed code and apply its fixes
- [X] T044 Check every row of the scenario table in `specs/047-phone-country-codes/quickstart.md` against a passing test, and add any that is missing
- [X] T045 Run `./vendor/bin/pint`, then `composer test`. Fix failures in the changed code and report any others
- [ ] T046 Only with the owner's approval, because it makes paid model calls: run `php artisan eval:compare` against `evals/baselines/` and report changes in the guest and reservation cases under `evals/cases/`
- [X] T047 Run the `/frontend-apply-changes` skill to hand `contracts/api.md` and the latest-changes document to the frontend project

---

## Dependencies & Execution Order

```text
Setup → Foundational → US1 → US2 → US3 → US4 → Polish
```

| Story | Really needs | Why |
|---|---|---|
| US1 | Foundational | the normalizer, and an import that never passes a bad number |
| US2 | US1 | the trait does the refusing |
| US3 | US1 | reuses the trait on users and hotels |
| US4 | Foundational | placed last because its tests save guests and users in the full form |

Inside phases: T005 needs T002 and T003. T010 needs T005. T007 needs T005 and T006. T014 needs T013. T028 needs T025 and T026. T032 follows T031. T016 extends the file from T011, and T036 follows T024 in `WhatsAppDeviceTest.php`.

Between the end of US1 and the end of T026, a bad number on a reservation is refused by the model with the key `phone_number` instead of `guests.N.phone_number`. Do not release between them.

### Parallel opportunities

- Test tasks within one story are in different files and can be written together.
- Users (T029, T030) and hotels (T031, T032) do not overlap with reservations (T025, T026, T028).
- Test **runs** are never parallel on this machine: they share the worker databases.

```text
Foundational together: T002, T003, T004, T006, T009
US3 tests together:    T019, T020, T021, T022, T023, T024
US4 together:          T037, T038, T039
```

---

## Implementation Strategy

**MVP**: Phases 1 to 4 (T001 to T018) fix the reported bug on the guest screen and refuse bad numbers. Because the rule sits on the model, reservations already follow it too, but their error key and duplicate check are finished in US3, so **release from the end of US3**.

**Then**: US4 makes local numbers searchable. Release it with US3 if possible, since staff will search the way they type.

Stop at each checkpoint with its folders green. Commit only when the owner asks.
