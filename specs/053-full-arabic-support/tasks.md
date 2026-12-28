# Tasks: Full Arabic Support

**Input**: Design documents from `specs/053-full-arabic-support/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/](contracts/), [quickstart.md](quickstart.md)

**Tests**: Included, because the constitution (VIII) requires them. Write a story's tests first and see them fail.

**Organization**: By user story. US2 comes before US1: both are P1, and the daily screens need the language choice.

## Rules for every task

- **[P]** means different files and no unfinished dependency. Most sentence tasks are not [P], because they all edit `lang/ar.json`.
- **"Translate the sentences"** means, for every sentence a user can read in the named files:
  1. wrap it in `__('The sentence.')` and keep the English wording exactly;
  2. turn inserted values into placeholders, such as `__('Room :room is not ready.', ['room' => $number])`;
  3. use `trans_choice()` where a count changes the wording;
  4. turn a constant that holds a sentence into a method, because a constant cannot call `__()`;
  5. add the Arabic to `lang/ar.json`, using the term list in `docs/localization.md`;
  6. add missing field names to `attributes` in both `validation.php` files, with the words of the form label;
  7. remove the finished folder from the pending list in `TranslationCompletenessTest`.
- Leave developer texts alone: `app/Evals`, console commands, `LogicException` and append-only guards.
- Guest texts always pass their language explicitly. Never rely on the request's.
- Run one test run at a time on this machine.

## Phase 1: Setup

- [X] T001 Create `docs/localization.md`: the rules above, where each kind of text lives (data-model.md "Text files"), who translates what (research R5), and the term list as a table (English, Arabic, note) covering reservation, stay, check-in, check-out, no-show, room type, housekeeping, maintenance, activity, booking, voucher, sale, guest, task, team, staff role, permission, credits, plan, insight and recommendation. Reuse the words already in `lang/ar/voucher.php` and `lang/ar/notifications.php`
- [X] T002 Ask the owner to approve the term list in `docs/localization.md`, or name the reviewer (FR-027). Record the answer in that file. Later texts depend on it

---

## Phase 2: Foundational (blocks every story)

- [X] T003 [P] Write `tests/Feature/Core/RequestLocaleTest.php`: `X-Locale: ar` gives an Arabic message; no header, `fr` and an empty value give English; an Arabic `Accept-Language` alone gives English; a user whose saved language is `ar` gets English without the header; a wrong API key and an unknown `/api` route answer in Arabic with the header; a second request without the header is English again; a streamed response still sees the header's language
- [X] T004 [P] Write `tests/Feature/Invariants/TranslationCompletenessTest.php` (no database), failing by name for: a sentence passed to `__()` or `trans_choice()` in `app/` or `bootstrap/` with no entry in `lang/ar.json`; a file in `lang/en` and `lang/ar` whose keys or `:placeholders` differ; a plain sentence given to `apiResponse()`, `abort*()`, `withMessages()`, `$fail()`, `errors()->add()` or a user-facing exception. Folders not reached yet go in one pending list in the test, and developer-only texts in an exception list with a reason each
- [X] T005 [P] Write `tests/Feature/Invariants/GuestLocaleTest.php`: with `X-Locale: ar`, an English guest's booking update, proactive message, request notice and voucher email are English; with `X-Locale: en`, an Arabic guest's are Arabic. It must pass before the header goes live (T007)
- [X] T006 Create `app/Support/Localization/Locale.php`: supported languages `en` and `ar` listed once; `fromHeader()`; `forHotel(Hotel)` reading `general.language` through `HotelSettings::for()`; `as(string $locale, Closure)` which restores the previous language even on an exception
- [X] T007 Create `app/Http/Middleware/SetRequestLocale.php` and prepend it to the global middleware in `bootstrap/app.php`. It sets the language at the start of every request and never resets it (research R1). Depends on T006
- [X] T008 In `app/Enums/PhoneProblem.php` use `X-Locale` when the request has it, else the current rule. Extend `tests/Feature/Core/UserPhoneNumberTest.php`, also for a phone typed with Arabic-Indic digits, saved with Western ones (FR-013). Leave `app/Http/Controllers/Billing/OrderPaymentController.php` as it is
- [X] T009 Create `lang/en/` and `lang/ar/` versions of `validation.php`, `auth.php`, `passwords.php` and `pagination.php` from the framework's English files, with an `attributes` list, and `lang/ar.json` with the framework's own sentences: "Unauthenticated.", "This action is unauthorized.", "Too Many Attempts.", "Not Found", "Server Error", "The given data was invalid." and "(and :count more errors)" in its singular and plural forms
- [X] T010 In `bootstrap/app.php` translate framework errors when they are rendered: 401, 403, 404 (never the model name), 405, 419, 429, 500 and 503. Keep each response's shape and status. Hiding the model name changes one English text: list it in T068. Depends on T007, T009

**Checkpoint**: `RequestLocaleTest`, `TranslationCompletenessTest` and `GuestLocaleTest` pass; run `Core`.

---

## Phase 3: User Story 2 - Get the right language without asking (Priority: P1)

**Goal**: Everyone gets their language from the invitation onwards, and can change it once for every device.

**Independent Test**: Invite a user to an Arabic hotel, follow the link, sign in, change to English, and read `GET /api/user` with a new token.

### Tests

- [X] T011 [P] [US2] Write `tests/Feature/Core/AuthLocaleTest.php`: wrong password, throttled sign-in, two-factor failure, reset request and reset refusal are Arabic with the header; an invitation and a reset email are in the user's effective language, and their links carry `lang=ar` or `lang=en`
- [X] T012 [P] [US2] Write `tests/Feature/Superadmin/SuperadminLanguageTest.php`: `PATCH /api/superadmin/settings/me` saves `ar`, `null` returns to `en`, another value is `422`, a hotel user gets `403`, the change is recorded as `settings_updated`, and `GET /api/user` returns it
- [X] T013 [P] [US2] In `tests/Feature/Superadmin/` add to the impersonation tests: during a session `X-Locale: ar` gives Arabic messages, `PATCH /api/settings/me` is still refused, and the user's saved language is unchanged
- [X] T014 [P] [US2] Write tests for `body.reason` in `tests/Feature/Core/RefusalReasonTest.php`: `super_admin_token`, `unauthorized` and `account_has_owner`, the same in both languages, with today's status codes
- [X] T015 [P] [US2] Write `tests/Feature/Superadmin/HotelLanguageAtCreationTest.php`: `language: ar` on a new account, a new hotel and `hotel.language` on `POST /api/register` is stored; a hotel without one inherits its account's and stores nothing; another value is `422`; responses and today's defaults are unchanged without the field

### Implementation

- [X] T016 [US2] Add the three reasons in `app/Http/Middleware/DenySuperAdmin.php`, `app/Support/Superadmin/SecondOwner.php` and the 403 rendering in `bootstrap/app.php`, following [contracts/localization-api.md](contracts/localization-api.md)
- [X] T017 [US2] Create `app/Http/Controllers/Superadmin/PersonalSettingsController.php` (language only: `nullable`, `in:en,ar`) and its `PATCH /settings/me` route in `routes/superadmin.php`. Share the save and event-log code with `Core/PersonalSettingsController.php` instead of copying it
- [X] T018 [US2] Add the optional `language` (rule from the settings catalog) to `StoreAccountRequest.php` and `StoreHotelRequest.php` in `app/Http/Requests/Superadmin/` and `hotel.language` to `app/Http/Requests/RegisterUserRequest.php`. Add `start()` to `app/Services/Settings/SettingsWriter.php`, which validates starting values and puts them in the unsaved record, and use it in `AccountAdministration.php`, `HotelAdministration.php` (both in `app/Services/Superadmin/`) and `app/Http/Controllers/Auth/RegisterUserController.php`, so the language is in the row when `HotelOperationalDefaults` runs
- [X] T019 [US2] Translate the sentences in `app/Http/Controllers/Auth/`, `app/Http/Requests/` sign-in and password classes, `app/Http/Middleware/` and `app/Support/Impersonation/CurrentImpersonation.php`
- [X] T020 [US2] Translate `app/Notifications/UserInvitationNotification.php`, `app/Notifications/WelcomeNotification.php` and the framework's reset email; add `lang` to the link built by `ResetPassword::createUrlUsing()` in `app/Providers/AppServiceProvider.php`
- [X] T021 [US2] Publish the framework's mail views to `resources/views/vendor/mail/` and set `dir` and `lang` from the current language in the layout; add "Hello!", "Regards," and the "trouble clicking" sentence to `lang/ar.json`. Check one email in each language
- [X] T022 [US2] Update `docs/settings-api-documentation.md` and the authentication documentation for the header, reasons, new route and link parameter; write the "Stage 1" section of `specs/053-full-arabic-support/frontend-changes.md` from [contracts/dashboard.md](contracts/dashboard.md)

**Checkpoint (Stage 1)**: run `Core` and `Superadmin`, then the [stage steps](#at-the-end-of-every-stage).

---

## Phase 4: User Story 1 - Do daily hotel work in Arabic (Priority: P1) 🎯 MVP with US2

**Goal**: Every message met in daily work is in the user's language, and guests are unaffected.

**Independent Test**: The Stage 2 checks in [quickstart.md](quickstart.md).

### Tests

- [X] T023 [P] [US1] Write `tests/Feature/Reservations/DailyWorkArabicTest.php`: create a reservation, assign a room, check in, pay and check out in Arabic, asserting an Arabic message for each success; then a missing field (named as in `attributes`), a room clash, no availability and a missing permission
- [X] T024 [P] [US1] Write `tests/Feature/Tasks/SystemTaskLanguageTest.php`: cleaning, inspection, room change, cancellation request and maintenance tasks are titled in the hotel's language, whoever acts and whatever the header; a hotel that changes language keeps its old titles

### Implementation

- [X] T025 [US1] Translate the shared sentences in `app/Http/Controllers/Concerns/`, `app/Http/Requests/Generic/`, `app/Http/Requests/Concerns/`, `app/Rules/`, `app/Models/Concerns/SavesFullPhoneNumbers.php` and the repeated hotel refusals ("You must belong to a hotel." and similar); turn `"The selected {$invalidRelation} does not belong to you."` into one sentence with a translated relation name
- [X] T026 [US1] Translate the sentences of reservations and stays: `app/Http/Controllers/Reservations/`, their requests, `app/Support/Reservations/` (with `RoomHoldConflict` in `bootstrap/app.php`), `app/Services/Reservations/`, `StayLifecycleService.php`, `StayService.php`, `NoShowService.php`, `app/Models/Stay.php`, `CheckInOutException.php` and `InsufficientAvailabilityException.php`. **First** give the four refusals in research R3 a stable code and their facts, tested in both languages: the dashboard still reads their English text
  - The four texts were translated on 2026-12-27, after the dashboard that reads `reasons` was released
- [X] T027 [US1] Translate the sentences of rooms, housekeeping and maintenance: `app/Http/Controllers/Rooms/`, `app/Http/Controllers/Housekeeping/`, their requests, `AvailabilityService.php`, `HousekeepingService.php`, `MaintenanceService.php`, `HousekeepingException.php` and `app/Models/RoomType.php` (its saved default description uses the hotel's language)
- [X] T028 [US1] Translate the sentences of tasks and teams: `app/Http/Controllers/Tasks/`, their requests and `app/Services/Tasks/`
- [X] T029 [US1] Translate the sentences of activities and bookings: `app/Http/Controllers/Activities/`, their requests, `BookingService.php`, `BookingCancellationService.php`, `ActivityAvailabilityService.php` and `ActivityUnavailableException.php`
- [X] T030 [US1] Translate the sentences of guests, conversations and WhatsApp screens: `app/Http/Controllers/Concierge/`, their requests, `app/Services/Guests/`, `GuestIdentityService.php` and `app/Services/GuestRequestService.php`
- [X] T031 [US1] Translate the sentences of sales: `app/Http/Controllers/Finance/SaleController.php`, their requests, `app/Services/Sales/SaleService.php` and `app/Enums/SaleCategory.php`. Leave the import files for US5
- [X] T032 [US1] Create `lang/{en,ar}/system_tasks.php` and use it, with `Locale::forHotel()`, for the task titles and system-written descriptions in `HousekeepingService.php`, `MaintenanceService.php`, `BookingCancellationService.php`, `GuestRequestService.php` and `ProcessInboundWhatsAppMessageJob.php`. English wording stays the same. First check that no code finds a task by its title
  - The dashboard does find one: "Memory request — …". The task now has `memory_request`; the title was translated on 2026-12-27, after the dashboard that reads it was released
- [X] T033 [US1] In `app/Jobs/ProcessInboundWhatsAppMessageJob.php` send `UNAVAILABLE_REPLY` in the guest's language, by the rule used for the credits reply, and the `credits_exhausted` and `not_in_plan` replies in a paired staff member's `preferredLocale()`. Update every place that compares these texts, including `app/Evals/Drivers/ConciergeDriver.php`; cover both in `tests/Feature/Concierge/`
- [X] T034 [US1] Update the affected `docs/*-api-documentation.md` with one line each that points to `docs/localization.md`; write the "Stage 2" section of `specs/053-full-arabic-support/frontend-changes.md`

**Checkpoint (Stage 2)**: run `Reservations`, `Rooms`, `Housekeeping`, `Tasks`, `Activities`, `Concierge`, `Recommendations` and `Finance`, then the [stage steps](#at-the-end-of-every-stage).

---

## Phase 5: User Story 3 - Manage the hotel in Arabic (Priority: P2)

**Goal**: Setup, settings, roles, activity log, billing and reports in the admin's language.

**Independent Test**: The Stage 3 checks in [quickstart.md](quickstart.md).

### Tests

- [X] T035 [P] [US3] Write `tests/Feature/Core/LabelsTest.php`: every `Permission` case, permission group, settings section, usage feature and AI agent has a name in both languages; `GET /api/permissions` returns Arabic labels with unchanged `value`, `action` and `group`
- [X] T036 [P] [US3] Write `tests/Feature/Core/EventLogLabelsTest.php`: one stored event reads in Arabic and in English; `labels` covers the event, all fields in `changes`, `changed_fields` and `hidden_fields`, and enum values; typed text and typed reasons are not labelled; an unknown name falls back to readable English; the stored row is unchanged; `GET /api/history/{type}/{id}` gives the same
- [X] T037 [P] [US3] Write `tests/Feature/Core/HotelSetupLanguageTest.php`: a hotel created with `language: ar` has Arabic default teams and categories at once, and gets Arabic starter content; a hotel created in English, changed to Arabic, then given a preset has one Housekeeping and one Maintenance team; existing records keep their names; Arabic activity categories have a non-empty, unique slug

### Implementation

- [X] T038 [US3] Create `app/Support/Localization/Labels.php` and `lang/{en,ar}/labels.php` with `permissions`, `permission_groups`, `events`, `fields`, `enums`, `exports` and `reasons`. English values equal what `Str::headline()` or the current `label()` gives today. Extend `TranslationCompletenessTest` to require a name for every permission and every recorded event name
- [X] T039 [US3] Use `Labels` in `app/Http/Controllers/Core/PermissionController.php` and in `label()` of `app/Enums/MeterFeature.php` and `app/Enums/AiAgentName.php`
- [X] T040 [US3] Add `labels` to `app/Http/Resources/EventLogEntryResource.php` and names to `app/Support/Audit/EventLogFilters.php`, as in the contract. Take enum values from the subject model's casts, with no query per row
- [X] T041 [US3] Create `lang/{en,ar}/setup.php` keyed by preset item key and use it in `app/Support/Setup/PresetCatalog.php`; the wizard shows the names it will create, in the hotel's language. Translate the sentences of `PresetRecommender.php`, `RoomNumberPlanner.php`, `HotelSetupService.php`, `HotelSetupController.php` and `app/Http/Requests/Setup/`
- [X] T042 [US3] In `app/Support/Housekeeping/HotelOperationalDefaults.php` and the name matching in `app/Services/HotelSetupService.php` find a default by its name in either language, create it in the hotel's language, and build slugs from the item key (research R7)
- [X] T043 [US3] Translate the sentences of hotel administration: the rest of `app/Http/Controllers/Core/`, their requests, `app/Services/Settings/` and `app/Services/Superadmin/UserAdministration.php`
- [X] T044 [US3] Translate the sentences of billing and credits: `app/Http/Controllers/Billing/`, `app/Services/Billing/`, `app/Models/CreditRateSet.php` and `app/Exceptions/Billing/`; compare the existing `lang/ar/billing.php` with the term list
- [X] T045 [US3] Translate the sentences of knowledge, voucher templates and reports: `app/Http/Controllers/Knowledge/`, `app/Services/Knowledge/`, `app/Http/Requests/Vouchers/`, `app/Services/Vouchers/`, `app/Services/Metering/` and `app/Services/Reports/`. If a cached report holds text, add the language to its cache key
- [X] T046 [US3] Check every class in `app/Notifications/` in Arabic, including `TaskMail.php`, and translate any text left. `PlatformAlertNotification.php` stays in English: put it in the exception list of `TranslationCompletenessTest`
- [X] T047 [US3] Update `docs/staff-roles-api-documentation.md`, `docs/event-log-api-documentation.md`, `docs/settings-api-documentation.md` and the setup documentation; write the "Stage 3" section of `specs/053-full-arabic-support/frontend-changes.md`

**Checkpoint (Stage 3)**: run `Core`, `Billing`, `Knowledge` and `AiPlatform`, then the [stage steps](#at-the-end-of-every-stage).

---

## Phase 6: User Story 4 - Read AI insights and recommendations in Arabic (Priority: P2)

**Goal**: AI text written for staff is in the hotel's language, and guests see no difference.

**Independent Test**: The Stage 4 checks in [quickstart.md](quickstart.md).

### Tests

- [X] T048 [P] [US4] In `tests/Feature/AiPlatform/` and `tests/Feature/Recommendations/` test with faked agents that the instructions name the hotel's default language, ignore the header and the user's language, and keep categories, ids and refs in English
- [X] T049 [P] [US4] In `tests/Feature/AiPlatform/AiAdvisorControllerTest.php` test: Arabic message, Arabic reply language; image or number only, the user's language; tools see English whatever `X-Locale` says; the language is restored after an exception

### Implementation

- [X] T050 [US4] Add one instruction to `app/Ai/Agents/InsightsAgent.php` and `app/Ai/Agents/RecommendationAgent.php`: write staff text in the hotel's default language; keep categories, ids and refs as given
- [X] T051 [US4] In `app/Services/Ai/AdvisorTurn.php` run the agent inside `Locale::as('en', …)` and use the user's `preferredLocale()` when the message has no letters. Texts shown to the user keep their explicit language
- [X] T052 [US4] Translate the sentences of `app/Http/Controllers/AiPlatform/`, `app/Http/Controllers/Recommendations/`, `app/Services/Recommendations/`, `app/Services/Ai/`, `app/Services/RecommendationOutcomeService.php` and `app/Services/RecommendationDeliveryService.php`
- [X] T053 [US4] Ask the owner before any real AI call: (a) generate insights and recommendations once for an Arabic and an English hotel and read them; (b) run a paid `eval:compare` for the concierge. Record the decision and results under T053 in `specs/053-full-arabic-support/tasks.md`
  - **Decision (owner, 2026-12-27)**: neither (a) nor (b) is run. No real AI call was made in Stage 4: the instructions are
    tested with faked agents only, so the Arabic a real model writes has not been read. Before relying on it, generate once
    for an Arabic hotel (quickstart Stage 4). The concierge's instructions did not change.
- [X] T054 [US4] Update the insights, recommendations and advisor documentation in `docs/`; write the "Stage 4" section of `specs/053-full-arabic-support/frontend-changes.md`

**Checkpoint (Stage 4)**: run `AiPlatform`, `Recommendations` and `Concierge`, then the [stage steps](#at-the-end-of-every-stage).

---

## Phase 7: User Story 5 - Work with files in Arabic (Priority: P3)

**Goal**: Exports and imports work in both languages.

**Depends on**: T038 (labels).

**Independent Test**: Export each list in Arabic, open it, and import a file with Arabic headings.

### Tests

- [X] T055 [P] [US5] In `tests/Feature/ImportExport/ExportControllerTest.php` test for all four lists, in Excel and CSV, with `X-Locale: ar`: Arabic headings, statuses and yes/no; dates still dates and amounts still numbers; the Excel sheet is right to left; English output and SQL exports are unchanged
- [X] T056 [P] [US5] Write `tests/Feature/ImportExport/ArabicImportTest.php`: Arabic headings and statuses, and a file mixing both languages, map the same as English; every Arabic export heading that has an import field is recognised; Arabic-Indic digits are read; row problems, warnings and the report are in the uploader's language although a worker writes them
- [X] T057 [P] [US5] Add the same for the sales import and its template in `tests/Feature/Finance/`

### Implementation

- [X] T058 [US5] In `app/Support/Export/ModuleExport.php` translate headings only when they are written, keep the English column keys for date formats, take values from `Labels`, and set the Excel sheet right to left in Arabic; translate titles in `ReservationsExport.php`, `BookingsExport.php`, `GuestsExport.php` and `ActivitiesExport.php`, and the row-limit sentence in `app/Services/Exports/DataExporter.php`
- [X] T059 [US5] Add Arabic entries to `header_synonyms`, `status_labels` and the field labels in `config/reservation_import.php`, and Arabic yes/no and primary values in `app/Support/Import/Reservations/RowNormalizer.php`. Write headings as `ImportFileReader::normalizeHeader()` returns them
- [X] T060 [US5] Run `app/Jobs/PrepareReservationImportJob.php` and `app/Jobs/WriteReservationImportJob.php` inside `Locale::as()` with the uploader's `preferredLocale()`; translate the sentences in `app/Support/Import/`, `app/Http/Controllers/ImportExport/` and the report headings in `ImportReportExport.php`
- [X] T061 [US5] In `app/Support/Sales/SaleImportTemplate.php` and `app/Support/Sales/SaleImportFile.php` offer the template in the request's language, accept headings and categories in both, and translate the help and problems
- [X] T062 [US5] Update the export, import and sales documentation in `docs/`; write the files part of the "Stage 5" section of `specs/053-full-arabic-support/frontend-changes.md`

**Checkpoint**: run `ImportExport` and `Finance`.

---

## Phase 8: User Story 6 - Run the platform in Arabic (Priority: P3)

**Goal**: Super admin messages in both languages. The language choice itself is done in US2.

**Independent Test**: Go through the platform screens in Arabic, and start and end a support session.

- [X] T063 [P] [US6] Write `tests/Feature/Superadmin/SuperadminArabicTest.php`: one success and one refusal in Arabic for accounts, users, plans, payments, credits, global knowledge and support sessions
- [X] T064 [US6] Translate the sentences in `app/Http/Controllers/Superadmin/`, `app/Http/Requests/Superadmin/` and `app/Services/Superadmin/`, including the notes in `AiCostController.php`. **First** give the "account-wide role" refusal of a hotel move a `reason` (research R3)
  - The reason is `staff_have_account_role`. The sentence itself stays in English until the dashboard reads the reason; it is
    listed in `tcHeldBack()` of `TranslationCompletenessTest`
- [X] T065 [US6] Update the super admin documentation in `docs/`; write the platform part of the "Stage 5" section of `specs/053-full-arabic-support/frontend-changes.md`

**Checkpoint (Stage 5)**: run `Superadmin`, then the [stage steps](#at-the-end-of-every-stage).

---

## Phase 9: Finish

- [X] T066 Search all of `app/` for sentences no earlier task named (start with `app/Models/`, `app/Exceptions/`, `app/Support/` and `app/Policies/`) and translate them. Then delete the pending list in `tests/Feature/Invariants/TranslationCompletenessTest.php`, so new English-only text fails by name
- [X] T067 [P] Add to `CLAUDE.md`: sentences go through `__()` with Arabic in `lang/ar.json`; guest texts name their language; text saved for the team uses `Locale::forHotel()`; clients read `body.reason`; a new permission or event needs a name in `lang/{en,ar}/labels.php`
- [X] T068 [P] Write `docs/latest-changes-<date>.md` for the header, reasons, labels, `language` fields and new route. Clients without the header see one change: the "not found" text no longer names a model (T010)
- [X] T069 Run the `/simplify` skill, then `./vendor/bin/pint` and `composer test`
- [X] T070 Run every check in `specs/053-full-arabic-support/quickstart.md` and record what needs people: wording approval (SC-006) and the staff trial (SC-002)
  - **Checked (2026-12-28)**: every automatic check, and the Stage 1 to 5 lists through the feature tests that cover them. One
    Arabic Excel export, one Arabic CSV and the Arabic sales template were opened in Excel 16. Not checked: the dashboard's own
    screens, and Stage 4's list with a real model (declined in T053)
  - The owner approved the Stage 5 wording on 2026-12-28 (SC-006)
  - **Still needs people**: the trial of the daily tasks by Arabic-reading staff (SC-002), which no stage has recorded yet
- [ ] T071 Run the `frontend-apply-changes` skill with `specs/053-full-arabic-support/frontend-changes.md`, once per released stage. Tick this after the Stage 5 handoff. Never edit the frontend from here

## At the end of every stage

1. The reviewer approves the stage's Arabic texts.
2. Run `/simplify`, `./vendor/bin/pint` and `composer test`.
3. Commit only when the owner asks. The backend goes live before the dashboard.
4. Run T071 for that stage.

## Dependencies

```text
Setup → Foundational → US2 (Stage 1) → US1 (Stage 2) → US3 (Stage 3) → US5 ─┐
                                     └→ US4 (Stage 4)                       ├→ Finish
                                     └→ US6 ────────────────────────────────┘
```

- US1 needs the reasons and sign-in texts of US2 before the dashboard can use it.
- US5 needs the labels of US3 (T038). US4 and US6 need only US2.
- T002 blocks the final Arabic wording, not the code.

## Parallel examples

- Foundational: T003, T004 and T005.
- Tests inside a story: T011, T012, T013, T014 and T015; T023 with T024; T035, T036 and T037; T048 with T049; T055, T056 and T057.
- Sentence tasks run one after another, because they share `lang/ar.json`.

## Implementation strategy

**MVP**: Phases 1 to 4 (US2 and US1): staff can choose Arabic and do daily work. Release Stage 1, then
Stage 2, and let Arabic-reading staff try it before starting Stage 3.
