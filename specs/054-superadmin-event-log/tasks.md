# Tasks: Super Admin Event Log

**Input**: Design documents from `specs/054-superadmin-event-log/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contract](contracts/superadmin-event-log-api.md), [quickstart.md](quickstart.md)

**Tests**: Included, because constitution VIII requires them. Write each story's tests first and see them fail.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different files, no unfinished dependency
- **[Story]**: the user story in spec.md
- Test runs are never parallel to each other: they share the worker databases.

---

## Phase 1: Setup

- [X] T001 Check that Postgres is reachable (`docker compose -f .postgres/compose.yaml up -d`), then run `php artisan test tests/Feature/Superadmin --parallel --processes=4` and note any failure that exists before this work

---

## Phase 2: Foundational

**Purpose**: Every new platform event carries its mark, account and name. All stories need this.

### Tests

- [X] T002 Extend `tests/Feature/Superadmin/PlatformAuditTest.php`: a row from `recordPlatform()` has `is_platform` true, `hotel_id` null, and the right `hotel_group_id` for each kind of subject in research R2 (account, hotel, subscription, order, user attached to an account directly, user attached only through a hotel, super admin, plan). A row from `record()` has `is_platform` false and `hotel_group_id` null. After a hotel moves, its earlier row keeps the first account and the move's row has the new one. Each model of research R3 gives the name listed there. The migration's `UPDATE` marks old `platform.*` and `billing.*` rows, and leaves a shared knowledge row and a hotel's row unmarked
- [X] T003 Extend `tests/Feature/Core/RecordedTypesTest.php`: every platform subject (data-model.md, "Record types") has a slug from `HistorySubjects::slugFor()`, and `HistorySubjects::slugs()` holds none of the seven new slugs

### Implementation

- [X] T004 Create `database/migrations/2026_12_28_000001_mark_platform_events.php`: `is_platform` boolean default `false`; `hotel_group_id` uuid nullable, no foreign key; partial indexes `event_log_platform_index` on `(occurred_at, id)` and `event_log_platform_account_index` on `(hotel_group_id, occurred_at, id)`, both `WHERE is_platform`; one SQL `UPDATE` marking rows with `hotel_id IS NULL` whose `event_type` starts with `platform.` or `billing.`. `down()` removes all four
- [X] T005 In `app/Models/EventLog.php`, add both columns to `$fillable`, cast `is_platform` to boolean, and add `account()`: belongs to `HotelGroup` on `hotel_group_id`, `withTrashed()`
- [X] T006 [P] Add `eventLogName(): ?string` to `HotelGroup`, `Plan`, `PlanVersion`, `Subscription`, `Order`, `CreditRateSet`, `TopupPack` and `ExchangeRate` in `app/Models/`, with the names in research R3. Format the order's total with `Money::minorUnits()` from `app/Support/Billing/Money.php`. Store data only, no translatable words
- [X] T007 In `app/Support/Audit/EventLogger.php`, make `recordPlatform()` write `is_platform` true and `hotel_group_id` from a private `accountIdOf(Model $subject)` following research R2. `write()` stays the only place these rows are built, and hotel rows keep the defaults
- [X] T008 [P] In `app/Support/Audit/HistorySubjects.php`, add a `PLATFORM_ONLY` list with the slugs `plan`, `plan-version`, `subscription`, `order`, `credit-rate-set`, `topup-pack` and `exchange-rate`, and a `platformSlugs()` that adds `hotel-account`, `hotel` and `user`. `slugFor()` and `classFor()` read it too; `slugs()` does not change
- [X] T009 Add the seven new slugs under `subjects`, and a name under `fields` for every field a platform event records (`hotel_id`, `hotel_group_id` and `group_role` have none today; check the rest in `app/Services/Superadmin/`), in `lang/en/labels.php` and `lang/ar/labels.php`, following the term list in `docs/localization.md`, and check `HistorySubjects::platformSlugs()` in the labels test of `tests/Feature/Invariants/TranslationCompletenessTest.php`, and the field names in `tests/Feature/Superadmin/EventLogTest.php` (T011)
- [X] T010 Run `tests/Feature/Superadmin`, `tests/Feature/Core` and `tests/Feature/Billing`, one after another

**Checkpoint**: New platform events are complete; nothing can read them yet.

---

## Phase 3: User Story 1 - See what happened on the platform (Priority: P1) 🎯 MVP

**Goal**: A super admin reads every platform event, newest first, in pages.

**Independent Test**: Suspend an account, edit a hotel and publish a plan version, open the log, and see all three with names, in time order.

### Tests for User Story 1

- [X] T011 [US1] Create `tests/Feature/Superadmin/EventLogTest.php` for `GET /api/superadmin/event-log`, checking the entry shape in the contract:
  - three actions by two super admins appear newest first; entries of the same instant keep a stable order across pages
  - a suspension shows `context.reason`; a hotel edit shows old and new values; `context.ip` is present
  - a scheduled trial expiry has `actor_kind` `system` and a null `actor`
  - an impersonation start and end name the super admin and the user; a guest edited in the session does not appear
  - these do not appear: a booking, a shared knowledge change, and a hotel row whose `hotel_id` was set to null
  - an entry still reads after its user is hard-deleted, and after its account is deleted
  - an entry refuses an update and a delete (the guard in `app/Models/EventLog.php`), and the log has no write route
  - every changed field of a platform event has an Arabic name
  - `per_page=101` gives `422`; `X-Locale: ar` gives Arabic labels
- [X] T012 [P] [US1] Add `GET /event-log` to the dataset in `tests/Feature/Superadmin/AccessGuardTest.php`, and add tests there that an account owner and an impersonation session get `403`
- [X] T013 [P] [US1] In `tests/Feature/Core/EventLogControllerTest.php`, add a test that a hotel admin's list never holds a platform event about their own hotel or account

### Implementation for User Story 1

- [X] T014 [US1] Create `app/Http/Resources/Superadmin/EventLogEntryResource.php`, extending `app/Http/Resources/EventLogEntryResource.php`: add `account` (`id`, `name`, or null), leave out `ai`, `account_wide`, `changed_fields`, `hidden_fields` and `subject.history_url`, and keep `context.ip`. Give the parent a small overridable method for the IP rule instead of copying `toArray()`
- [X] T015 [US1] Create `app/Http/Requests/Superadmin/EventLogIndexRequest.php`: `authorize()` as its siblings do; `per_page` integer 1 to 100, default 25; `page` integer from 1
- [X] T016 [US1] Create `app/Http/Controllers/Superadmin/EventLogController.php` with `index()`: `EventLog` where `is_platform`, eager-loading `account` and `actor`, ordered by `occurred_at` then `id`, both descending, paginated, through `apiResponse()`. Add the message's Arabic to `lang/ar.json` if it is new
- [X] T017 [US1] Add `Route::get('/event-log', ...)` at the top level of `routes/superadmin.php`, in no group
- [X] T018 [US1] Run `tests/Feature/Superadmin`, then `tests/Feature/Core`

**Checkpoint**: The log is readable. This is the MVP.

---

## Phase 4: User Story 2 - Find specific events (Priority: P1)

**Goal**: Filters by account, actor, kind, action, record, result and date, with choices from the system.

**Independent Test**: Create events for two accounts by two actors on different days; each filter, and a combination, returns exactly the matching entries.

### Tests for User Story 2

- [X] T019 [US2] Extend `tests/Feature/Superadmin/EventLogTest.php`:
  - `account_id` returns events on the account, its hotels, users, subscription and orders, and none of another account; after a hotel moves, its earlier events stay with the first account
  - each other filter in the contract alone, then three combined; `from` and `to` include both UTC days
  - an account or action with no entries gives an empty list
  - `422` naming the parameter for a malformed uuid, an unknown `subject_type`, `subject_id` without `subject_type`, an unknown `result`, and `to` before `from`
- [X] T020 [US2] In the same file, test `GET /api/superadmin/event-log/filters`: only actors and actions present in platform events, a hard-deleted actor under their saved name, the platform record types, and Arabic labels
- [X] T021 [P] [US2] Add `GET /event-log/filters` to `tests/Feature/Superadmin/AccessGuardTest.php`, for every refused caller of T012, and check that a refused caller sending an invalid filter gets `403`, not `422`
- [X] T022 [P] [US2] In `tests/Feature/Core/EventLogFiltersTest.php`, check that the hotel's choices hold no platform action or new record type

### Implementation for User Story 2

- [X] T023 [US2] Create `app/Support/Audit/EventLogQuery.php` holding the filter clauses and ordering now in `app/Http/Controllers/Core/EventLogController.php`, taking the starting query, the validated filters and a timezone. Use it in that controller with no change in behaviour, and run `tests/Feature/Core`
- [X] T024 [US2] Add the contract's filters to `app/Http/Requests/Superadmin/EventLogIndexRequest.php`: `account_id`, `actor_id` and `subject_id` uuid; `actor_kind` and `event_type` one or several, comma-separated, `event_type` at most 50; `subject_type` in `HistorySubjects::platformSlugs()` and required with `subject_id`; `result` from `EventResult`; `from` and `to` as `Y-m-d`, `to` on or after `from`. Share the comma-splitting with `app/Http/Requests/EventLogIndexRequest.php`
- [X] T025 [US2] Use `EventLogQuery` in `app/Http/Controllers/Superadmin/EventLogController.php`, with timezone `UTC` and the `account_id` clause on `hotel_group_id`
- [X] T026 [US2] Add the platform choices to `app/Support/Audit/EventLogFilters.php` with the body in the contract, sharing the actor-name lookup with the hotel's choices. Use a plain `DISTINCT` over `is_platform` rows (research R7)
- [X] T027 [US2] Add `filters()` to `app/Http/Controllers/Superadmin/EventLogController.php` and its route to `routes/superadmin.php`
- [X] T028 [US2] Run `tests/Feature/Superadmin`, then `tests/Feature/Core`

**Checkpoint**: The log answers questions about one account, person or day.

---

## Phase 5: User Story 3 - See who entered the platform (Priority: P2)

**Goal**: Super admin sign-ins, sign-outs and failed attempts are recorded as platform events.

**Independent Test**: Sign in, sign out and enter a wrong password as a super admin, and find three entries with the right results.

### Tests for User Story 3

- [X] T029 [US3] In `tests/Feature/Core/SignInsRecordedTest.php`, replace "records no sign-in or sign-out of a super admin, or for a session ending" (it encodes the old rule) with:
  - a super admin's sign-in and sign-out each give one row with `is_platform` true, no hotel and them as actor
  - a wrong password and a wrong second-step code each give a `failed` row with no actor, reason `password` or `two_factor`, and no trace of what was typed; a wrong password gets the same answer as an unknown email
  - ending an impersonation session gives no sign-out row
  - a super admin still signs in when the entry cannot be written
- [X] T030 [P] [US3] In `tests/Feature/Superadmin/EventLogTest.php`, check that these rows appear in the platform log with their IP address, that a hotel user's sign-in does not, and that no hotel's log holds a super admin's

### Implementation for User Story 3

- [X] T031 [US3] In `app/Support/Audit/EventLogger.php`, make `recordSignIn()` write a super admin's event as a platform event, with the current hotel cleared as `recordPlatform()` does; staff rows do not change
- [X] T032 [US3] In `app/Http/Controllers/Auth/AuthenticatedSessionController.php`, stop `recordSignIn()` skipping super admins and correct its comment; an unknown email still records nothing
- [X] T033 [US3] Run `tests/Feature/Core`, then `tests/Feature/Superadmin`

**Checkpoint**: All three stories work.

---

## Phase 6: Finish

- [X] T034 [P] Write `docs/superadmin-event-log-api-documentation.md` from the contract, including the limits: older entries have no account, a moved hotel's move is under the new account, and a session that times out has no end entry
- [X] T035 [P] Update `docs/event-log-api-documentation.md`: super admin sign-ins are now recorded, in the platform log, with a link to it
- [X] T036 [P] Update the "Activity log" section of `CLAUDE.md`: platform events are written only by `EventLogger::recordPlatform()`, and by `recordSignIn()` for a super admin; both set the mark, and `recordPlatform()` the account, a new platform subject needs a `HistorySubjects::PLATFORM_ONLY` slug and an `eventLogName()`, and super admins read them at `/api/superadmin/event-log`
- [X] T037 Extend `app/Console/Commands/SeedBenchmarkVolumeCommand.php` with an option that seeds platform rows beside the hotel's, across many accounts. Measure SC-004 on a `_bench` database as quickstart.md says, checking `DB_DATABASE` first, and record the times in `docs/event-log-performance.md`. Add an index only if a filter takes over 2 seconds
- [X] T038 Walk through the scenarios in `specs/054-superadmin-event-log/quickstart.md`
- [X] T039 Run the `/simplify` skill on the changes and apply its fixes
- [X] T040 Run `./vendor/bin/pint`, then `composer test`. Never edit an invariant test only to make it pass
- [X] T041 Write `specs/054-superadmin-event-log/frontend-changes.md` (the platform log screen: list, entry details, filters, account link, Arabic), then run the `frontend-apply-changes` skill. Edit no frontend code

---

## Dependencies

```text
Setup → Foundational → US1 → US2 ─┐
                         └→ US3 ──┴→ Finish
```

- US2 adds filters to US1's endpoint. US3's recording (T029, T031, T032) needs only Foundational; T030 needs US1.
- T004 → T005 → T007. T008 before T009.
- T023 before T025. T026 before T027.
- T037 to T041 run in order.

## Parallel examples

- Foundational: T006 and T008.
- US1 tests: T012 and T013, beside T011.
- US2 tests: T021 and T022, beside T019.
- Finish: T034, T035 and T036.

## Implementation strategy

**MVP**: Phases 1 to 3. The log is readable, unfiltered.

Then add US2, which makes it useful across many accounts, and US3. Release all three together: the frontend gets one
handoff, after the backend is finished. Commit only when the owner asks.
