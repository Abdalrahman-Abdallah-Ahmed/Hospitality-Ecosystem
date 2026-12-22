# Implementation Plan: Country Codes on All Phone Numbers

**Branch**: `047-phone-country-codes` | **Date**: 2026-12-22 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/047-phone-country-codes/spec.md`

## Summary

The import already turns local numbers into full ones with `PhoneNormalizer`. That class moves out
of the import, becomes strict, and is applied when a guest, user or hotel is **saved**, so no entry
point can skip it. Code that looks a person up before saving completes the number first, so
duplicates are still found. List search also ignores the leading 0. Inbound WhatsApp recognition
does not change: it already compares digits, and now the saved digits are always complete.
See [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: `giggsey/libphonenumber-for-php-lite` ^9.0, already installed. Nothing new to install.

**Storage**: PostgreSQL. No migration ([R8](research.md#r8-no-migration)).

**Testing**: Pest on real Postgres ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server. No new route, job, lane, permission or AI tool.

**Project Type**: JSON API web service

**Performance Goals**: No extra query when a number starts with `+` or `00`, or is not being changed and is already full. At most one query, for the hotel's country, otherwise. Webhook recognition runs the same queries as today.

**Constraints**: The saved form keeps the digits indexes usable: `PhoneNumber::DIGITS_SQL` is not edited. Recognition stays an exact match. Records holding an old incomplete number stay editable.

**Scale/Scope**: 1 moved class, 3 new classes, about 20 changed files in `app/`, 2 new language files, about 8 test folders, 7 docs.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | The saved record holds the full number; the AI only passes on what it was given |
| II. Preserve and Evolve | Pass | Reuses the import's normalizer and library instead of adding a second one ([R1](research.md#r1-one-normalizer)) |
| III. Tenant Isolation | Pass | Lookups keep their hotel filter. Search conditions are added inside the scoped query. Cross-hotel tests added |
| IV. Permission-Based Authorization | Pass | No endpoint or permission added |
| V. AI through tools | Pass | AI writes get the rule from the same model save; the tools report the refusal |
| VI. Auditability | Pass | Saves go through the model, so audit records hold the full number |
| VII. Data integrity | Pass | Enforced on the model, not in the database: the check needs the hotel's country, and old rows must stay savable ([R8](research.md#r8-no-migration)) |
| VIII. Tested at the boundary | Pass | A failing test for the reported bug first, then one per entry point |
| IX. Spec-driven delivery | Pass | Spec 047 |
| Guest identity is conservative | Pass | Exact match on the full number; foreign numbers are never guessed |
| Imports normalize and report | Pass | A dropped number is a warning on its row |
| Internationalization | Pass | Errors in English or Arabic, in the user's language ([R11](research.md#r11-language-of-the-errors)) |
| Breaking changes documented | Pass | `docs/latest-changes-2026-12-22.md`, then the frontend handoff |

**Gate result**: Pass. Re-checked after Phase 1: unchanged.

## Project Structure

### Documentation (this feature)

```text
specs/047-phone-country-codes/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/{api,ai-tools}.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
app/Support/
├── PhoneNumber.php                          # comment only: what is stored now
├── PhoneNormalizer.php                      # moved from Support/Import, strict; lookupDigits()
└── Import/Reservations/{RowNormalizer,RowValidator,ImportWarning,ReservationImportResolver,ReservationImportWriter}.php
app/Enums/PhoneProblem.php                   # new: country_unknown, unrecognized
app/Models/Concerns/SavesFullPhoneNumbers.php # new: the rule, on save
app/Rules/FullPhoneNumber.php                # new: sign-up only, for the `hotel.phone` error key
app/Models/
├── {Guest,User,Hotel}.php                   # use the trait; Hotel::phoneCountry()
├── Stay.php                                 # search
└── Concerns/Filterable.php                  # search
app/Services/GuestIdentityService.php        # completes the number before matching
app/Services/Guests/GuestRegistrar.php       # refuses a bad number before matching
app/Support/Reservations/{ReservationGuestSync,ReservationCreator}.php
app/Http/Requests/{RegisterUserRequest,CheckPairedRequest}.php
app/Http/Controllers/Concierge/WhatsAppController.php  # profile phone after pairing
app/Ai/Tools/{CreateGuestTool,UpdateGuestTool,CreateReservationTool,UpdateReservationTool}.php
app/Ai/Tools/{GetGuestsTool,GetBookingsTool,GetReservationsTool}.php
app/Ai/Tools/Admin/Concerns/AdminToolSupport.php
lang/{en,ar}/phone.php                       # new
database/factories/HotelFactory.php          # valid WhatsApp number

tests/Feature/
├── Concierge/{GuestPhoneNumberTest,SenderRecognitionServiceTest,WhatsAppDeviceTest}.php
├── {Core,Reservations,ImportExport,Superadmin,AiPlatform}/   # one test per entry point
└── Invariants/TenantIsolationTest.php       # same number at another hotel

docs/{guest,reservations,user-management,hotel,whatsapp-device,superadmin-accounts}-api-documentation.md
docs/register-api-update.md, docs/latest-changes-2026-12-22.md
```

**Structure Decision**: The existing layered layout. `app/Rules` is new and holds one class.

## Delivery order

1. The normalizer, then the import, which must stop passing incomplete numbers before the save
   rule exists.
2. The rule on guests, with matching before saving, so a local number does not create a duplicate
   guest (story 1). Then the refusals (story 2).
3. Reservations, AI tools, users, hotels and sign-up (story 3). First release point.
4. Search, AI lookups and the pairing check (story 4).
5. Docs, then `/simplify`, Pint and `composer test`, then the frontend handoff.

## Risks

| Risk | Handling |
| --- | --- |
| Many tests use bare numbers (`201222333444`) at a hotel with no country, which is now refused | Give the test hotel `country_code => 'EG'` or write the number with `+`. Almost all test numbers are valid; about 16 are not and need replacing. Never loosen the rule for tests |
| Guests are saved in the background (contact times) while holding an old incomplete number | An unchanged number never blocks a save (FR-009); covered by a test |
| WhatsApp sends a number the library calls invalid (some Mexican mobiles) while a user pairs | Pairing still succeeds; only filling the profile phone is skipped |
| The Admin AI adds a country code of its own guess | Tool descriptions say to pass the number as given. The answer shows the saved number |

Changing AI tool descriptions is normally measured with `eval:compare`, which costs money. It is
left for the owner to decide and is not a task gate.
