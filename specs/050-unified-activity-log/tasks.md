---

description: "Task list for the unified activity log"
---

# Tasks: Unified Activity Log

**Input**: Design documents from `specs/050-unified-activity-log/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/](contracts/), [quickstart.md](quickstart.md)

**Tests**: Required (constitution VIII). Write a story's tests first and see them fail.

**Organization**: One phase per user story, in the order of spec.md.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different files, no dependency on an unfinished task
- **[Story]**: the user story in spec.md
- All paths are in this repository. The screens are in [frontend-changes.md](frontend-changes.md) and are built by a frontend session after T056 (T018, T019, T024, T035 to T037 and T050 moved there)

Rules for every task: `EventLogger` is the only place a row is built. Never lift the tenant scope to read the log. Never store a password, code, hash, token, message text or cost. Run one backend test run at a time. Never edit a shipped migration or weaken an invariant test. Never edit `D:\ecosystem-frontend`, except the handoff in `doc\backend-handoff\`.

---

## Phase 1: Setup

- [X] T001 Confirm spec 049 (simple sales) is committed, create branch `050-unified-activity-log` from it, check that `.specify/feature.json` names `specs/050-unified-activity-log`, start Postgres with `docker compose -f .postgres/compose.yaml up -d`, and run `composer test` once for a green baseline. Then recheck plan.md "Depends on" against what 049 shipped: `Sale`, `EventLogger`'s `import` actor kind, and `app/Support/Sales/RoomOccupancy.php`, which reads `event_log`

---

## Phase 2: Foundational (blocks every story)

- [X] T002 Rename `app/Enums/AiActivityResult.php` to `app/Enums/EventResult.php` (`succeeded`, `refused`, `failed`) and update its uses in `app/Http/Requests/AiActivityIndexRequest.php`, `app/Models/AiActivity.php`, `app/Support/Ai/{AiActionRecorder,AiActivityRecorder,AiCostContext,AiRun}.php` and `tests/Feature/Invariants/AdminToolPermissionTest.php`
- [X] T003 Create `database/migrations/2026_12_26_000001_extend_event_log.php` as in data-model.md: `subject_type` and `subject_id` "now nullable"; `subject_name` and `actor_name` "string(255), nullable"; `result` "string(16), default `succeeded`"; `ai_category`, `ai_agent` and `ai_trigger_kind` "string(32), nullable"; `ai_tool` "string(255), nullable"; `ai_run_id` "uuid, nullable"; `conversation_id` "string(36), nullable", no foreign key; `ai_usage` "json, nullable"; and the five listed indexes, two of them partial
- [X] T004 Update `app/Models/EventLog.php`: the new columns in `$fillable`, casts to `EventResult`, `AiActivityCategory`, `AiAgentName`, `AiTriggerKind` and array. The append-only guard stays
- [X] T005 Add a record name to `app/Models/Concerns/RecordsEvents.php`: `eventLogName(): ?string`, null by default, built only from the record's own loaded columns (no query). Implement it on the already recorded models in `app/Models/` that have a natural name (guest name, room number, room type, activity, booking item, knowledge title, staff role, voucher template, task title). Return null for AI insights, recommendations and guest memories (research R9). Add `eventHiddenFields(): array`, empty by default: `Task` returns title, description and guest signal when `created_by` is `ai` or `guest`; `AiInsights` its title and description; `Recommendation` its reasons. Include `Sale` (item name). A task written by the AI or for a guest has no name
- [X] T006 Extend `EventLogger::write()` in `app/Support/Audit/EventLogger.php` to fill `actor_name`, `subject_name` (cut to 255), `context.hidden_fields`, `result`, `ai_run_id` (whenever a run is open) and, when the actor kind is `ai_agent`, `ai_category = data_change`, `ai_agent` (from the AI context, else the open run, else `unattributed`), `ai_tool` and `conversation_id`. Keep writing `context.ai`. During an impersonation session `actor_name` is the super admin's
- [X] T007 Extend `tests/Feature/Core/EventLogTest.php`: names are stored and survive deletion of the actor and the record; an AI write carries category, agent, tool, run and conversation; a staff write has none; names are never taken from AI-written text, including when staff edit a task the AI wrote

**Checkpoint**: rows carry everything the log needs. Nothing reads it yet; `/api/ai-activity` still works.

---

## Phase 3: User Story 1 - See everything that happened in the hotel (P1) 🎯 MVP

**Goal**: an admin reads every entry of the hotel they work in, newest first.

**Independent test**: a staff member, an AI agent and a scheduled process each change a record; all three appear in order.

### Tests

- [X] T008 [P] [US1] Create `tests/Feature/Core/EventLogControllerTest.php`: newest first; entries with equal times paged with none skipped or repeated; body shape of contracts/event-log-api.md; entries of deleted records and people keep their names; `per_page` default 25, max 100; a session's entry names the super admin and `impersonated_user_id`, without `ip`; hidden text absent and listed in `hidden_fields`, for an AI entry, for a staff edit of an AI-written task and for an older task entry without stored names; `changes` holding a plain value or a list returned as they are; write methods `405`
- [X] T009 [P] [US1] Add to `tests/Feature/Invariants/TenantIsolationTest.php` a test that another hotel's entries and platform rows (null `hotel_id`) never appear in `/api/event-log`, including for an owner working in one hotel of two
- [X] T010 [P] [US1] Create `tests/Feature/Invariants/EventLogAccessTest.php`: hotel admin `200`; employee whose role grants every permission `403`; super admin's own token `403`; impersonated admin `200`
- [X] T011 [P] [US1] Create `tests/Feature/Core/RecordedTypesTest.php`: every model in `app/Models` using `RecordsEvents` (found automatically), plus an explicit list in the test of the other subjects given to `EventLogger::record()` (hotel, user, hotel setup, knowledge rebuild and hotel account), has a slug in `HistorySubjects`; name the missing one on failure

### Implementation

- [X] T012 [P] [US1] Add `browse(User $user): bool` to `app/Policies/EventLogPolicy.php`, returning `isAdmin()`, with a comment on why it has no permission (research R8). `viewAny()` stays on `history.view`
- [X] T013 [P] [US1] Add list-only slugs to `app/Support/Audit/HistorySubjects.php` for every recorded type without a history page (user, team, hotel, hotel account, task category, activity category, hotel policy, staff role, knowledge document, knowledge rebuild, voucher template, reservation guest, reservation room, recommendation outcome, hotel setup). `READABLE` gains none
- [X] T014 [P] [US1] Create `app/Support/Audit/HiddenText.php`: given an entry, applies both rules of research R10 and returns the changes without the hidden values plus the names left out, including the `reason` of an entry when it quotes a guest
- [X] T015 [US1] Create `app/Http/Resources/EventLogEntryResource.php` with the contract's shape: `actor` and `subject` from the stored names (never loading the record), `history_url` only for readable types, `changed_fields` from the context, `account_wide` from `context.level`, `changes` in any stored shape, `context` without internal keys, `ip` left out for a super admin or an actor who no longer exists, no cost
- [X] T016 [US1] Create `app/Http/Requests/EventLogIndexRequest.php` (paging only for now) and `app/Http/Controllers/Core/EventLogController.php` with `index`: authorize `browse`, `403` `You must belong to a hotel.` without a hotel, order by `occurred_at` then `id` descending, load actors only to decide on `ip`. Register `GET /event-log` in `routes/api.php`
- [X] T017 [US1] Add `/api/event-log` to the cost datasets in `tests/Feature/Invariants/CostVisibilityTest.php`, and to `tests/Inventory/entry_points.php` if `EntryPointInventoryTest` names it

**Checkpoint**: run `tests/Feature/Core`, then `tests/Feature/Invariants`.

---

## Phase 4: User Story 2 - Narrow the log with filters (P1)

**Goal**: filters that combine, with choices supplied by the backend.

**Independent test**: with mixed entries, each filter alone and several together return only matching entries.

### Tests

- [X] T020 [P] [US2] Create `tests/Feature/Core/EventLogFiltersTest.php`: each parameter of the contract alone; combinations; comma-separated values; both end dates included in a hotel whose timezone is not UTC; no match gives an empty list; an unknown action, tool, type, kind, agent or result gives `422` keyed by the parameter; `subject_id` without `subject_type` refused; ids of another hotel give an empty list; `/filters` lists staff since deleted, only this hotel's actions and tools, and no guest; an employee gets `403` on `/filters`

### Implementation

- [X] T021 [US2] Create `app/Support/Audit/EventLogFilters.php`: fixed choices from the enums and `HistorySubjects::slugs()`; `event_types`, `ai_tools` and staff `actors` (latest name) from the hotel's log by loose index scan (research R11)
- [X] T022 [US2] Add the rules to `app/Http/Requests/EventLogIndexRequest.php` and the filters to `EventLogController::index`, reusing the hotel-local date handling of `AiActivityController`
- [X] T023 [US2] Add `filters` to `app/Http/Controllers/Core/EventLogController.php` (plain array body) and `GET /event-log/filters` to `routes/api.php`; cover it in the datasets of T010 and T017

**Checkpoint**: the log is useful by itself through the API. The AI activity endpoint still exists beside it.

---

## Phase 5: User Story 3 - Follow AI actions in the same log (P2)

**Goal**: all AI activity in the one log behind "AI activity only"; the old screen, endpoint and table are gone.

**Independent test**: the AI-only filter shows everything the old list showed for a period, each action once.

### Tests

- [X] T025 [P] [US3] Move `tests/Feature/AiPlatform/{AiActivityRecorderTest,AiActivityCoverageTest,AiActivityJobsTest,AiActivityOutreachTest}.php` to `EventLog` rows: one entry per changed record, never two for the same change; refused, failed (surviving the rollback) and unaudited-only writes leave one entry; runs keep usage, tool choice and guardrails; outreach names the guest as actor even when staff triggered it
- [X] T026 [P] [US3] Replace `tests/Feature/AiPlatform/AiActivityApiTest.php` with `tests/Feature/AiPlatform/EventLogAiTest.php`: `actor_kind=ai_agent` returns every category and nothing else; filters by category, agent, tool, run and conversation; `GET /api/ai-activity` is `404`
- [X] T027 [P] [US3] In `tests/Feature/Recommendations/RecommendationOutcomeTest.php`, assert a guest's answer to a pitch appears once, with its field changes, and an outcome recorded for an unpitched recommendation keeps its own entry. Update the outcome event checks in `tests/Feature/Recommendations/RecommendationMatchingTest.php`
- [X] T028 [P] [US3] Create `tests/Feature/AiPlatform/MoveAiActivitiesMigrationTest.php`: a matched row is not copied and its audit row is stamped; runs, refusals, failures and outreach are copied with the person as actor; a row without a run matches only within 5 seconds; the table is gone

### Implementation

- [X] T029 [US3] Add to `app/Support/Audit/EventLogger.php` one method for AI entries with an explicit actor, optional record, category, result, reason, run fields and optional id, written even while recording is paused; it counts toward an open capture as an audited write
- [X] T030 [US3] Make `app/Support/Ai/AiActivityRecorder.php` (`dataChange`, `outreach`, `run`) write through T029, same signatures except `changesCount`, which goes. Reasons stay cut to 200
- [X] T031 [US3] In `app/Support/Ai/AiActionRecorder.php`, write a success entry only when no audited write was captured. In `app/Support/Ai/AiRun.php`, back-fill the late conversation id on `event_log`. Drop `AiActivity` from `NOT_HOTEL_DATA` in `EventLogger`
- [X] T032 [US3] Add a skip hook to `app/Models/Concerns/RecordsEvents.php` (records by default). Use it in `app/Models/RecommendationOutcome.php` when `app/Observers/RecommendationOutcomeObserver.php` writes the outreach entry, which then carries the outcome's change set. Both must share one rule for "is outreach"
- [X] T033 [US3] Create `database/migrations/2026_12_26_000002_move_ai_activities_to_event_log.php` (research R13), in plain SQL without models. `down()` recreates the empty table
- [X] T034 [US3] Delete `app/Models/AiActivity.php`, `app/Http/Controllers/AiPlatform/AiActivityController.php`, `app/Http/Requests/AiActivityIndexRequest.php`, `app/Http/Resources/AiActivityResource.php` and the `/ai-activity` route. Move the remaining tests that read `AiActivity` to `EventLog`: find them with `grep -rl AiActivity tests`, including `tests/Pest.php`, `tests/Feature/{Billing,Concierge}/` and the four invariant tests, keeping each assertion as strict as it was

**Checkpoint**: run `tests/Feature/AiPlatform`, `Recommendations`, `Concierge`, `Billing`, then `Invariants`, one after the other. From here both repositories must be released together.

---

## Phase 6: User Story 4 - No unrecorded staff actions (P2)

**Goal**: staff account changes, teams, categories, policies, the hotel record, sign-ins and account-wide settings are in the log.

**Independent test**: each kind of change, made as ordinary staff, leaves exactly one entry.

### Tests

- [X] T038 [P] [US4] Create `tests/Feature/Core/StaffChangesRecordedTest.php`: create, update and delete of each of the six models leaves one entry with the right actor and fields; an unchanged save leaves none; creating or editing a user together with their role leaves one entry, and a role-only change is `user.staff_role_assigned`; a password change names the field and stores no value or hash; `HotelPolicy.content` by name only; hotel settings leave only `hotel.settings_updated`, plus `hotel.guest_memories_toggled` when that switch changes, as today; registration leaves one `hotel.registered`; deleting a team used by the hotel also leaves `hotel.updated`
- [X] T039 [P] [US4] Create `tests/Feature/Core/SignInsRecordedTest.php`: signed in (after the second step when two-factor is on), signed out, wrong password, wrong second-step code, suspended (`refused`); unknown email and expired challenge record nothing; responses are identical to today; no password or code in any row; super admins skipped; ending an impersonation session leaves no `user.signed_out`; a failure while recording does not fail the sign-in
- [X] T040 [P] [US4] In `tests/Feature/Core/AccountSettingsControllerTest.php`, assert one entry per hotel of the account, `account_wide` true, a shared `change_id`, and none in another account
- [X] T041 [P] [US4] In `tests/Feature/Superadmin/ImpersonationTest.php`, change the `changed_fields` assertions for the five models to the fields now recorded with values. Add that a super admin's platform change to a user or hotel leaves its `platform.*` event and no hotel entry

### Implementation

- [X] T042 [US4] In `app/Models/Concerns/RecordsEvents.php`, add name-only fields, recorded in `context.changed_fields` and enough on their own to record an update. Create `app/Models/Concerns/RecordsHotelSideEvents.php`, which uses it and skips when the signed-in user is a super admin outside a session
- [X] T043 [US4] Use that trait, with the fields of data-model.md "Newly recorded models" and a record name, on `app/Models/{Team,TaskCategory,ActivityCategory,HotelPolicy,Hotel}.php`. Record the `hotel.updated` entry when a deletion clears hotel defaults, for every caller. Delete `app/Models/Concerns/RecordsImpersonatedWrites.php` and `EventLogger::recordSessionWrite()`
- [X] T044 [US4] Use it on `app/Models/User.php`, `password` by name only, with `eventVerbFor()` giving `staff_role_assigned` or `password_changed` when that is the only change. Remove the separate event from `app/Http/Controllers/Core/UserController.php`, keeping its staff notice, and save without recording in `app/Http/Controllers/Auth/PasswordController.php`
- [X] T045 [US4] In `app/Http/Controllers/Auth/RegisterUserController.php`, pause recording for the user and hotel, then record `hotel.registered` as the new owner
- [X] T046 [US4] In `app/Services/Settings/SettingsWriter.php`, save without recording; for an account, write one `settings_updated` row per hotel of the account with a shared `change_id`, or one without a hotel when the account has none
- [X] T047 [US4] In `app/Http/Controllers/Auth/AuthenticatedSessionController.php`, record sign-in, sign-out and failed attempts (research R6): against the home hotel, failed ones with no actor, through `defer(..., always: true)`. Ending an impersonation session records no sign-out

**Checkpoint**: run `tests/Feature/Core`, `Superadmin`, `Tasks`, `Activities`, `AiPlatform`, then `Invariants`, one after the other.

---

## Phase 7: User Story 5 - Keep the history of one record (P2)

**Goal**: the history panel works as before, from the same source.

**Independent test**: change a reservation; its history and the log show the same entry.

- [X] T048 [P] [US5] In `tests/Feature/Core/HistoryTypesTest.php`, assert the history entry and the log entry of one change have the same id; an employee with `history.view` reads history and gets `403` on the log; the response shape is unchanged; the new list-only slugs are `404` on `/api/history`
- [X] T049 [US5] Fix what T048 finds in `app/Http/Controllers/Core/HistoryController.php` and `app/Http/Resources/EventLogResource.php`; expose none of the new columns there, nor `context.hidden_fields`

---

## Phase 8: Polish

- [X] T051 Add `--events` to `app/Console/Commands/SeedBenchmarkVolumeCommand.php`: rows for one hotel by a single `generate_series` insert, refusing any database not ending in `_bench`. Seed 1 million and time the first page and `/filters` with no filter and with each filter alone, including a value matching one row. Each must answer within 2 seconds; add an index only where one misses, in a new migration. Record the numbers in `docs/event-log-performance.md`
- [X] T052 [P] Create `docs/event-log-api-documentation.md` from the contract, including failed sign-ins, home-hotel sign-ins and `hidden_fields`. Delete `docs/ai-activity-api-documentation.md` and fix every link to it
- [X] T053 [P] Update `docs/{history,user-management,hotel,settings,staff-roles,superadmin-impersonation}-api-documentation.md`, and write `docs/latest-changes-<date>.md` with the removed endpoint and its parameter mapping
- [X] T054 [P] Update `CLAUDE.md`: how a new model is recorded (fields, name-only fields, name, slug), the one writer, admins-only access, and removal of `RecordsImpersonatedWrites`
- [X] T055 Run `/simplify` on the change, then a code review on the Opus model (owner's choice, 2026-12-25) and fix what it finds, then `./vendor/bin/pint`, then `composer test`
- [X] T056 Run the `frontend-apply-changes` skill: it writes the handoff into `D:\ecosystem-frontend\doc\backend-handoff\` from [frontend-changes.md](frontend-changes.md) and sends it to a frontend session
- [ ] T057 Once the frontend session has reported that it is finished, follow quickstart.md by hand against both applications. Fix backend problems here; send frontend problems to the frontend session

---

## Dependencies

- Setup → Foundational → everything else.
- US1 → US2 → US3: each builds on the same controller.
- US4 needs Foundational for the backend, and US1 to be visible. It can be built before or after US3. T042 and T032 both edit `RecordsEvents.php`, so do not work on them at the same time.
- US5 needs US3 and US4, so it checks the final state.
- T051 comes after US3. T055, T056 and T057 are last, in that order.

Within a story: tests, then support classes and models, then controller and route.

## Parallel examples

- **US1**: T008–T011 together, then T012, T013 and T014 together.
- **US3**: T025–T028 together.
- **US4**: T038–T041 together. T045, T046 and T047 touch different files once T042–T044 are done.
- **Polish**: T052, T053 and T054 together.

Writing test files in parallel is fine. *Running* backend tests is not: runs share the worker databases.

## Implementation strategy

1. **MVP**: Phases 1–3. Admins can read the whole log through the API. The old AI screen still works, and AI runs are not in the log yet.
2. Phase 4 makes it usable in a busy hotel. Phases 1–4 can be released alone, after a handoff of their screens (as in T056, limited to US1 and US2); nothing has been removed.
3. Phase 5 removes the AI activity endpoint, and the handoff its screen. Release both repositories together.
4. Phase 6 closes the recording gaps. Phase 7 proves the history panel still works.
5. Phase 8, then release.

Commit after each phase, only when the owner asks.
