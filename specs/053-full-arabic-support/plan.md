# Implementation Plan: Full Arabic Support

**Branch**: `053-full-arabic-support` | **Date**: 2026-12-26 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/053-full-arabic-support/spec.md`

## Summary

The dashboard sends its language with every request in an `X-Locale` header, and one middleware sets
it for that request. Backend sentences go through the translator, with English kept in the code as the
fallback and Arabic in `lang/ar`. Names the backend owns (permissions, export headings, event names)
come from shared label files. Text saved for many readers (system task titles, AI insights, starter
content) is written in the hotel's default language. Super admins get a way to save their language.

The largest part is the dashboard: about 60 pages and 259 components, all with English in the code.
It is handed over to the frontend repository, stage by stage. Decisions are in
[research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13. Dashboard: Next.js 16.4.5, React 19.2.4.

**Primary Dependencies**: Backend: nothing new. Dashboard: `next-intl` is recommended (it supports
Next 16); the frontend session makes the final choice.

**Storage**: PostgreSQL. No migration: `users.locale` and the hotel setting `general.language` exist
([data-model.md](data-model.md)).

**Testing**: Pest on real Postgres, plus two translation checks that need no database
([quickstart.md](quickstart.md)). Dashboard: Playwright in both languages.

**Target Platform**: Linux server. No new job, lane or worker.

**Project Type**: JSON API with a separate web dashboard.

**Performance Goals**: No new query per request. Switching language shows in under 2 seconds.

**Constraints**: Stored values never change. Guest text never follows the staff member's language. A
client that sends no `X-Locale` gets the same English as today, so the backend can go live first.

**Scale/Scope**: About 345 controller responses, 133 places that write validation messages, 26
exception classes, 4 list exports, 2 imports, 6 setup presets, 3 creation forms, 1 new route. No new permission or model.

## Constitution Check

Checked against v3.1.1.

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Only presentation changes; stored codes stay |
| II. Preserve and Evolve | Pass | Extends the existing `lang/` files, `users.locale` and `LanguageDetector` |
| III. Tenant Isolation | Pass | The header sets a language only and is never used to find data |
| IV. Permission-Based Authorization | Pass | A user's own language needs no permission; the super admin route sits in `routes/superadmin.php` |
| V. AI through tools | Pass | Tools run in English whatever the screen language, so their behaviour does not move |
| VI. Auditability | Pass | Stored events are not rewritten; labels are added when read |
| VII. Integrity | Pass | Default teams and presets are matched in both languages, so none is created twice |
| VIII. Tested at the boundary | Pass | API tests per stage and two invariant tests |
| IX. Spec-driven, incremental | Pass | Five stages, each released alone |
| Technology Stack | Pass | The dashboard runs Next.js 16.4.5 and React 19.2.4, inside the allowed ranges |
| Internationalization | Pass | This feature completes "MUST support English and Arabic" |
| API Design | Pass | Additive: a header, a `reason`, label fields, optional `language` fields and one route |

Re-checked after Phase 1, and again after `/speckit-analyze`: unchanged.

**One spec, five stages**: Principle IX suggests splitting large changes. The stages share one header,
one term list and one completeness check, so separate specs would repeat them. Each stage is still
released and tested alone.

## Project Structure

### Documentation (this feature)

```text
specs/053-full-arabic-support/
├── plan.md, research.md, data-model.md, quickstart.md
├── contracts/
│   ├── localization-api.md    # header, reasons, labels, super admin language
│   └── dashboard.md           # what the dashboard must do
├── frontend-changes.md        # written at the end of each stage, for the handoff
└── tasks.md                   # /speckit-tasks
```

### Source Code (repository root)

```text
app/
├── Http/Middleware/SetRequestLocale.php        (new) X-Locale, registered globally
├── Support/Localization/Locale.php             (new) supported languages; as(); forHotel()
├── Support/Localization/Labels.php             (new) enum, field and event names
├── Http/Controllers/**, Http/Requests/**       sentences through __()
├── Exceptions/**, Services/**                  same
├── Http/Controllers/Superadmin/PersonalSettingsController.php   (new, language only)
├── Http/Requests/ (account, hotel, registration), Services/Superadmin/, Services/Settings/SettingsWriter.php   language at creation
├── Http/Controllers/Core/PermissionController.php       translated labels
├── Http/Resources/EventLogEntryResource.php    +labels
├── Support/Export/                             headings, values, right-to-left sheet
├── Support/Import/, Support/Sales/             Arabic headings and values; uploader's language
├── Support/Setup/PresetCatalog.php, Support/Housekeeping/HotelOperationalDefaults.php
├── Ai/Agents/InsightsAgent.php, RecommendationAgent.php   write in the hotel's language
├── Services/Ai/AdvisorTurn.php                 runs in English; falls back to the user's language
└── Services/ (tasks created by the system)     titles in the hotel's language
bootstrap/app.php                               middleware; framework refusals; RoomHoldConflict
lang/ar.json                                    (new) Arabic for sentences written in code
lang/{en,ar}/  validation, auth, passwords, pagination, labels, setup, system_tasks   (new)
resources/views/vendor/mail/                    (new) staff email layout, right to left
config/reservation_import.php                   Arabic headings and statuses
docs/localization.md                            (new) rules and the Arabic term list
tests/Feature/Invariants/TranslationCompletenessTest.php   (new)
tests/Feature/Invariants/GuestLocaleTest.php               (new)
tests/Feature/Core/RequestLocaleTest.php                   (new)
```

**Structure Decision**: The existing Laravel structure, with one small `Support/Localization`
namespace. Dashboard code stays in its own repository and is never edited from here.

## Delivery Stages

Each stage ends with its module tests, `/simplify`, `composer test`, docs, wording approval and a
frontend handoff.

| Stage | Backend | Dashboard (handed over) | Stories |
| --- | --- | --- | --- |
| 1. Foundation | Header and middleware, `reason` codes, framework and validation texts, field names, term list, super admin language route, language at hotel creation, invitation and reset emails with the shared email layout, invariant tests | Library, direction, switcher, shared components, sign-in screens | US2, base of US1 |
| 2. Daily work | Messages of reservations, rooms, guests, tasks, housekeeping, activities, bookings, sales and conversations; system task titles | The same screens | US1 |
| 3. Management | Permission and event labels, settings, billing, credits, reports, setup presets, remaining staff emails | The same screens | US3 |
| 4. AI text | Insights and recommendations in the hotel's language, advisor fallback | Direction of stored AI text | US4 |
| 5. Files and platform | Exports, imports, sales template, super admin messages | Import screens and all platform screens | US5, US6 |

The term list comes first because every later text uses it. Stage 1 must be live on the backend before
the dashboard starts sending `X-Locale`.

## Risks

| Risk | Answer |
| --- | --- |
| A staff member's language leaks into a guest message | Guest texts always name their language; `GuestLocaleTest`, written before the header goes live, runs guest sends under an Arabic request for an English guest, and the reverse |
| The dashboard compares English messages in three places, which translation would break | Stage 1 adds `reason` codes; the dashboard switches to them before it sends `X-Locale` |
| New English text is added later without Arabic | `TranslationCompletenessTest` names the sentence |
| An older screen is still English while the layout is right to left | Accepted between stages; missing text falls back to English |
| Machine-written Arabic reads badly | The term list and each stage's texts need the owner's reviewer (FR-027) |
| New AI instructions change quality | Paid `eval:compare` only if the owner agrees; the agents changed in Stage 4 have no eval cases today |

## Complexity Tracking

No violations.
