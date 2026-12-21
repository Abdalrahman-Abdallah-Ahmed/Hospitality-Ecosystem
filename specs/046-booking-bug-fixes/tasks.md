---

description: "Task list for the activity booking bug fixes"
---

# Tasks: Activity Booking Bug Fixes

**Input**: Design documents from `specs/046-booking-bug-fixes/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/](contracts/), [quickstart.md](quickstart.md)

**Tests**: Required. SC-001 asks for a test per bug that fails before the fix.

**Organization**: One phase per user story, in the plan's delivery order: US3, US1, US6, US2, US4, US5. US3 comes first because US2 cancels bookings through its locked path. US6 comes before US2, so a wrong link cannot get another guest's booking cancelled.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different files, no dependency on an unfinished task
- **[Story]**: the user story in spec.md

Rules for every task: name the hotel in every query, run one test run at a time, and never edit a shipped migration or weaken an invariant test.

---

## Phase 1: Setup

- [X] T001 Create branch `046-booking-bug-fixes` from `main`, start Postgres with `docker compose -f .postgres/compose.yaml up -d`, and run `php artisan test tests/Feature/Activities --parallel --processes=4` to confirm a green baseline

---

## Phase 2: Foundational (blocks every story)

- [X] T002 [P] Create `app/Enums/PriceBasis.php` with `PER_PERSON = 'per_person'` and `PER_BOOKING = 'per_booking'`
- [X] T003 [P] Create `app/Enums/BookingEndCause.php` with `reservation_cancelled`, `reservation_no_show`, `early_check_out`, `reservation_deleted`, and a method giving the cancellation reason text for each, naming the reservation change
- [X] T004 Create `database/migrations/2026_12_22_000001_add_price_basis_and_booking_value_fields.php`. `activities.price_basis`: string, not null, default `per_person`, check `per_person` or `per_booking`. `bookings`: `unit_price` decimal(12,2) null; `price_basis` string null with the same check; `value_entered` boolean not null default false; `cancellation_cause` string null. Write `down()`; no backfill
- [X] T005 Update `app/Models/Activity.php` (`price_basis` fillable, cast to `PriceBasis`, audited) and `app/Models/Booking.php` (casts and audit for the four new columns, none fillable)

**Checkpoint**: migrated, and the Activities tests are still green.

---

## Phase 3: User Story 3 - A booking's status can be trusted (P1)

**Goal**: Status changes are decided on the latest saved state, and attendance only from the booking's day (B3, B9; FR-011 to FR-014).

**Independent Test**: Confirm from a stale copy after a cancel, and mark tomorrow's booking attended. Both are refused.

### Tests (write first, see them fail)

- [X] T006 [P] [US3] Create `tests/Feature/Activities/BookingStatusConcurrencyTest.php`, in the pattern of `BookingCapacityConcurrencyTest.php`: confirm and cancel from stale copies in both orders, 100 times, always end cancelled; the same on two connections at once; editing a stale cancelled booking is refused; two "attended" calls keep the first time and meter once; a direct cancel racing an approval of the guest's request on two connections does not deadlock
- [X] T007 [P] [US3] Create `tests/Feature/Activities/BookingAttendanceDateTest.php`: attended and no-show refused before the booking's date in hotel time (use a non-UTC hotel near midnight); accepted on the day; attendance time in the future or on a day before the booking refused; a time with no offset read as hotel time; undated bookings accepted

### Implementation

- [X] T008 [US3] In `app/Services/BookingService.php`, make `moveTo()` run in a transaction that locks and re-reads the booking row, decides from that status, saves through the model, and brings the caller's instance up to date. Meter only when the status moved. Keep `cancel()` closing the open request, booking locked first
- [X] T009 [US3] In `app/Services/BookingCancellationService.php`, lock the booking before the request task in `approve()` and `decline()`, so the order is always reservation → activity → booking → request
- [X] T010 [US3] In `app/Services/BookingService.php`, refuse `realise()` and `markNoShow()` when `scheduled_date` is after the hotel's today, and refuse an attendance time in the future or before the booking date. Do this inside the lock, with messages naming the date
- [X] T011 [US3] Read `realised_at` without an offset as hotel time in one shared place used by `app/Http/Controllers/Activities/BookingController.php` and `app/Ai/Tools/UpdateBookingStatusTool.php`
- [X] T012 [US3] Run the Activities, Concierge and AiPlatform folders. Correct only tests that marked future bookings attended, by moving their dates

**Checkpoint**: B3 and B9 fixed.

---

## Phase 4: User Story 1 - The AI books only what is really available (P1) 🎯 MVP

**Goal**: No AI booking for an unidentified activity, a passed time or an unstated party (B1, B4, B10; FR-001 to FR-005).

**Independent Test**: Try the Concierge tool with an unknown activity, a passed time and no party size. No booking is saved.

### Tests (write first, see them fail)

- [X] T013 [P] [US1] In `tests/Feature/Concierge/ConciergeBookingToolsTest.php`, add: unknown, deleted, other-hotel and non-UUID `activity_id` with an `item_name`, each refused; the name of a catalogue activity in other case and spacing refused with its id; true free text still booked; missing, zero and negative `pax` refused; a passed time today refused even while the window is open
- [X] T014 [P] [US1] In `tests/Feature/Activities/ActivityAvailabilityServiceTest.php`, add: 10:00 refused at 17:00 for a 10:00–12:00 window; at 10:05 refused by default and accepted with `allowLateStart`; an activity with no hours; a date-only booking today; today `past` with reason `past_time` once all windows ended, and not suggested as a nearby date
- [X] T015 [P] [US1] In `tests/Feature/Activities/BookingControllerTest.php`, add: a late walk-up accepted while the window is open and refused after with `unavailable.reason` `past_time` and `overridable` false; a party change on a booking whose time passed still accepted
- [X] T016 [P] [US1] In `tests/Feature/AiPlatform/AdminWriteToolsTest.php`, add: `CreateActivityBookingTool` refuses a missing `pax` and accepts a late start inside an open window

### Implementation

- [X] T017 [US1] Add `PAST_TIME = 'past_time'` (not overridable) to `app/Enums/ActivityUnavailableReason.php` and its message to `app/Exceptions/ActivityUnavailableException.php`
- [X] T018 [US1] In `app/Services/ActivityAvailabilityService.php` and `app/Support/Activities/DayAvailability.php`, check the start time against the hotel's current minute after the opening-hours rule, add the `allowLateStart` parameter, and report today as past once all windows ended
- [X] T019 [US1] In `app/Services/BookingService.php`, pass `allowLateStart` from `takeStaffBooking()` and `update()`; `create()` stays strict and imports stay unchecked
- [X] T020 [US1] In `app/Ai/Tools/CreateBookingTool.php`, refuse an `activity_id` that is not a UUID or not found, refuse an `item_name` equal to a catalogue activity (ignoring case and repeated spaces) and give its id, and require `pax` of at least 1 in the schema and in `handle()`, using the messages in `contracts/ai-tools.md`
- [X] T021 [P] [US1] In `app/Ai/Tools/CreateActivityBookingTool.php`, require `pax` in the schema and in `handle()`
- [X] T022 [P] [US1] In `app/Ai/Tools/GetActivitiesTool.php`, return `past_time` instead of `past_date` for a finished today
- [X] T023 [P] [US1] In `app/Ai/Prompts/Concierge/Sections/RequestsBookingsEscalation.php`, add the number of people to what must be settled before booking
- [X] T024 [US1] Run the Activities, Concierge and AiPlatform folders, and add `pax` to existing tool calls in tests that omitted it

**Checkpoint**: B1, B4 and B10 fixed.

---

## Phase 5: User Story 6 - A booking belongs to the right guest (P2, before US2)

**Goal**: A booking can only be linked to a reservation or stay its guest is part of (B8; FR-025, FR-030, FR-033).

**Independent Test**: Book for one guest with another guest's reservation. It is refused and nothing is saved.

### Tests (write first, see them fail)

- [X] T025 [P] [US6] Create `tests/Feature/Activities/BookingGuestLinkTest.php`: another guest's reservation and stay refused on create and edit; the primary guest, a named companion and a stay's guest accepted; no link saved when staff choose none, even if the guest has a reservation; notes on an old wrongly linked booking still editable; cancelled and no-show reservations refused; imports unaffected
- [X] T026 [P] [US6] In `tests/Feature/AiPlatform/AdminWriteToolsTest.php`, add: `CreateActivityBookingTool` refuses another guest's reservation code, and still links the current stay of a guest in the house

### Implementation

- [X] T027 [US6] In `app/Services/BookingService.php`, add one check that the guest is the reservation's primary guest, on its guest list, or the guest of one of its stays. Call it from `takeStaffBooking()`, and from `update()` only when a link is sent
- [X] T028 [US6] In `app/Services/BookingService.php`, take a shared lock on the linked reservation before the activity lock in `create()`, and in `update()` when the link changes. Refuse a cancelled or no-show reservation after the lock; skip for imports
- [X] T029 [US6] Return the refusals as 422 messages from `app/Http/Controllers/Activities/BookingController.php`, moving the reservation-from-stay rule of `update()` into the service

**Checkpoint**: B8 fixed. Links are safe to act on.

---

## Phase 6: User Story 2 - Places are freed when the guest is not coming (P1)

**Goal**: Ending a reservation cancels its upcoming bookings, keeps prepaid ones, and tells staff before and after (B2; FR-006 to FR-010, FR-029, FR-031, FR-032).

**Independent Test**: Cancel a reservation with two upcoming bookings, one prepaid. One is cancelled, one kept, both listed, and the places can be booked again.

### Tests (write first, see them fail)

- [X] T030 [P] [US2] Create `tests/Feature/Reservations/ReservationActivityBookingsTest.php`, covering every acceptance scenario of Story 2 and the related edge cases: cancel, whole and last-room no-show, early last check-out, on-time check-out, deletion (also for a booking linked only through a stay), and the deprecated check-out by status edit; one of several rooms changes nothing; bookings linked only through a stay; yesterday's, attended and cancelled bookings untouched; a multi-day activity that started yesterday cancelled on cancel and no-show but kept on check-out; undated bookings cancelled on cancel and kept on check-out; prepaid kept; unlinked untouched; open request closed as approved; undo, reactivation and date change list bookings without changing them; a failing reservation change leaves bookings unchanged; audit shows actor, reason and `cancellation_cause`
- [X] T031 [P] [US2] Create `tests/Feature/Reservations/ReservationBookingImpactTest.php`: each action's lists match the later result; nothing is written; `stay_ids` gives empty lists unless those rooms together end the reservation; bad `action` and another reservation's stay are 422; another hotel's reservation is 404; each action is allowed with its permission and 403 without; the query count does not grow with the number of bookings
- [X] T032 [P] [US2] In `tests/Feature/Activities/BookingStatusConcurrencyTest.php`, add on two connections: a booking saved while its reservation is cancelled is refused or cancelled with it, and an edit during the cancellation does not deadlock
- [X] T033 [P] [US2] In `tests/Feature/Reservations/NoShowToolTest.php`, `tests/Feature/Reservations/StayAiToolsTest.php` and `tests/Feature/AiPlatform/AdminWriteToolsTest.php`, add: the confirmations name the affected and kept bookings in English and Arabic, and the results list them, including when `CheckOutTool` checks out several rooms that are together the last ones

### Implementation

- [X] T034 [US2] In `app/Services/BookingService.php`, let `cancel()` take an optional `BookingEndCause` stored in `cancellation_cause`
- [X] T035 [US2] Create `app/Services/ReservationBookings.php` with `affectedBy()`, `end()` and `needingAttention()` as in research R4. Preview and action share one selection query; bookings are locked in id order; prepaid ones are never changed
- [X] T036 [US2] In `app/Support/Reservations/ReservationCreator.php`, call `end()` when `update()` cancels, and in `delete()` before the reservation and its stays are deleted, and collect bookings needing attention on reactivation and date changes. Carry the result on `app/Models/Reservation.php` beside `roomWarnings`, and return it from `delete()`
- [X] T037 [US2] In `app/Services/NoShowService.php`, call `end()` where the reservation becomes a no-show, and return `activity_bookings` from the mark and undo results
- [X] T038 [US2] In `app/Services/StayLifecycleService.php`, call `end()` when the reservation becomes checked out before its planned departure, and return `activity_bookings`
- [X] T039 [P] [US2] Create `app/Http/Resources/AffectedBookingResource.php` with only `id`, `reference`, `item_name`, `scheduled_date`, `scheduled_time`, `pax`, `status` and `charge_model`
- [X] T040 [US2] Add the `activity_bookings` block as in `contracts/tenant-api.md` in `app/Http/Controllers/Concerns/HandlesFrontDeskActions.php`, `app/Http/Resources/ReservationResource.php` and `app/Http/Controllers/Reservations/ReservationController.php` (update, including the deprecated check-out, and destroy). Return `cancellation_cause` in `app/Http/Resources/BookingResource.php`
- [X] T041 [US2] Create `app/Http/Requests/ReservationBookingImpactRequest.php` and `app/Http/Controllers/Reservations/ReservationBookingImpactController.php`, authorized by the ability of the previewed action. Register `GET /reservation/{reservation}/activity-bookings/impact` in `routes/api.php` before the reservation resource
- [X] T042 [US2] Add the route to the dataset in `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php`, then run the Invariants folder. If the generic checks cannot drive the route, list it in `tests/Inventory/entry_points.php` with its isolation test from T031
- [X] T043 [US2] In `app/Ai/Tools/CancelReservationTool.php`, `app/Ai/Tools/NoShowTool.php` and `app/Ai/Tools/CheckOutTool.php`, add the bookings to the confirmation (English and Arabic) and the result, with the wording in one shared concern in `app/Ai/Tools/Concerns/`. `CheckOutTool` previews all its chosen rooms together and merges the bookings from each room's result. In the undo result and `app/Ai/Tools/UpdateReservationTool.php`, list bookings needing attention
- [X] T044 [US2] Run the Reservations, Activities, AiPlatform and ImportExport folders

**Checkpoint**: B2 fixed. All P1 stories done.

---

## Phase 7: User Story 4 - A booking shows the right value (P2)

**Goal**: Value follows the price basis, the party and the activity (B5, B6; FR-015 to FR-022).

**Independent Test**: $40 per person for 3 is $120; for 2 it is $80; moved to a $90 per-booking activity it is $90.

### Tests (write first, see them fail)

- [X] T045 [P] [US4] Create `tests/Feature/Activities/BookingValueTest.php`, covering every row of the value rule and edit table in `data-model.md`: both bases on the desk, both AI tools and the import; an included activity at full price; a later activity price change ignored; an entered value kept on party change and dropped on activity change; null returning to the calculated value; free text; zero price; a value too large refused with 422; an older booking without `unit_price`
- [X] T046 [P] [US4] In `tests/Feature/Activities/ActivityControllerTest.php`, add: `price_basis` defaults to `per_person`, can be set and changed, and refuses other values and null
- [X] T047 [P] [US4] In `tests/Feature/Recommendations/RecommendationOutcomeTest.php`, add: the booked outcome's value and currency follow the booking, and no second outreach entry is recorded
- [X] T048 [P] [US4] In `tests/Feature/Concierge/ConciergeReadToolsTest.php` and `tests/Feature/AiPlatform/AdminReadToolsTest.php`, add: prices come with their basis, and bookings show total, unit price, basis and how they are paid. In `tests/Feature/AiPlatform/AdminCreateToolsTest.php`, add: `CreateActivityTool` sets `price_basis`, defaults to `per_person` and refuses other values

### Implementation

- [X] T049 [US4] In `app/Services/BookingService.php`, calculate and store the value in `create()` and `update()` by the rule in `data-model.md`, treat a given `expected_value` as entered, and refuse a value above the column's limit. Remove the price fallback in `takeStaffBooking()`
- [X] T050 [P] [US4] Stop passing the activity price as `expected_value` in `app/Ai/Tools/CreateBookingTool.php` and `app/Support/Import/Reservations/ReservationImportWriter.php`
- [X] T051 [US4] Add a method to `app/Services/RecommendationOutcomeService.php` that copies the booking's value and currency to its booked outcome, and call it from `BookingService::update()` in the same transaction
- [X] T052 [P] [US4] Validate `price_basis` in `app/Http/Requests/StoreActivityRequest.php` and `app/Http/Requests/UpdateActivityRequest.php`, and accept `expected_value` (nullable, numeric, min 0) in `app/Http/Requests/UpdateBookingRequest.php`
- [X] T053 [P] [US4] Return `price_basis` in `app/Http/Resources/ActivityResource.php`, and `unit_price`, `price_basis` and `value_entered` in `app/Http/Resources/BookingResource.php`
- [X] T054 [P] [US4] Add "Price Basis" after "Price" in `app/Support/Export/ActivitiesExport.php`, and update the export tests in `tests/Feature/ImportExport/ExportControllerTest.php`
- [X] T055 [P] [US4] Show the basis with every price in `app/Ai/Tools/GetActivitiesTool.php`, `app/Ai/Tools/GetRecommendationsTool.php`, `app/Ai/Tools/GetOwnBookingsTool.php` and `app/Ai/Tools/GetBookingsTool.php`, and accept `price_basis` in `app/Ai/Tools/CreateActivityTool.php`
- [X] T056 [US4] Run the Activities, Concierge, Recommendations, AiPlatform, ImportExport and Invariants folders

**Checkpoint**: B5 and B6 fixed.

---

## Phase 8: User Story 5 - Reminders follow the booking (P2)

**Goal**: One reminder per booking schedule (B7; FR-023, FR-024).

**Independent Test**: Schedule a reminder and move the booking. The old one is skipped and one is sent for the new time.

### Tests (write first, see them fail)

- [X] T057 [P] [US5] In `tests/Feature/Recommendations/ProactiveTriggersTest.php`, add: a new row after a reschedule, before and after the first was sent; no new row for party, note or activity changes at the same time, or for a repeated run
- [X] T058 [P] [US5] In `tests/Feature/Recommendations/ProactiveGuardrailsTest.php`, add: a reminder for an old schedule is skipped as `booking_rescheduled`, the current one is sent, an unsent one names the new activity after an activity change at the same time, and a late reschedule follows the existing expiry rules

### Implementation

- [X] T059 [P] [US5] Add `BOOKING_RESCHEDULED = 'booking_rescheduled'` (does not defer) to `app/Enums/ProactiveSkipReason.php`
- [X] T060 [US5] Build the key `booking:{id}:{start as Unix time}` in one method on `app/Models/Booking.php`. Use it in `app/Services/Proactive/ProactiveTriggerFinder.php` and compare it in `app/Services/Proactive/ProactiveGuardrails.php`
- [X] T061 [US5] Run the Recommendations folder and update tests that expect the old key

**Checkpoint**: all ten bugs fixed.

---

## Phase 9: Polish and cross-cutting

- [X] T062 [P] Update `docs/booking-entity-documentation.md` and `docs/activity-api-documentation.md`: new fields, value rule, refusals, `past_time`, attendance times in hotel time
- [X] T063 [P] Update `docs/reservations-api-documentation.md` and `docs/stays-api-documentation.md` with the `activity_bookings` block and the preview route, and add the route to the permission reference in `docs/staff-roles-api-documentation.md`
- [X] T064 [P] Update `docs/proactive-messages-api-documentation.md` with `booking_rescheduled`
- [X] T065 Write `docs/latest-changes-<date>.md` for the day of the work, with a new section if the file exists: breaking changes first, then what the frontend must add
- [X] T066 Run the `/simplify` skill on the changed code and apply its fixes
- [X] T067 Check every row of the scenario table in `specs/046-booking-bug-fixes/quickstart.md` against a passing test, and add any that is missing
- [X] T068 Run `./vendor/bin/pint`, then `composer test`. Fix failures in the changed code and report any others
- [ ] T069 (Not run: the owner declined it on 2026-12-21) Only with the owner's approval, because it makes paid model calls: run `php artisan eval:compare` against `evals/baselines/` and report changes in the booking cases under `evals/cases/`

---

## Dependencies & Execution Order

```text
Setup → Foundational → US3 → US1 → US6 → US2 → US4 → US5 → Polish
```

| Story | Really needs | Why |
|---|---|---|
| US3 | Foundational | |
| US1 | Foundational | placed after US3 because both edit `BookingService` |
| US6 | Foundational | |
| US2 | US3, US6 | cancels through the locked path; relies on correct links |
| US4 | Foundational | uses the new columns |
| US5 | Foundational | no overlap with other stories |

T032 extends the file created in T006. T055 follows T022 in `GetActivitiesTool.php`, and T050 follows T020 in `CreateBookingTool.php`.

### Parallel opportunities

- Test tasks within one story are in different files and can be written together.
- US5 touches no file of US1, US3 or US6, except `app/Models/Booking.php` after T005.
- `app/Services/BookingService.php` is edited in US3, US1, US6, US2 and US4, so do those stories one after another.
- Test **runs** are never parallel on this machine: they share the worker databases.

```text
US4 together: T045, T046, T047, T048
Then T049, and together: T050, T052, T053, T054, T055
```

---

## Implementation Strategy

**MVP**: Phases 1 to 4 (T001 to T024). They fix five bugs (B1, B3, B4, B9, B10), including the ones that oversell activities.

**Then**: US6 and US2 together free the places of guests who are not coming. US4 and US5 can each ship on their own.

Stop at each checkpoint with its folders green. Commit only when the owner asks.
