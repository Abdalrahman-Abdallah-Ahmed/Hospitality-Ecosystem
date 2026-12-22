---

description: "Task list for the booking lifecycle"
---

# Tasks: Booking Lifecycle

**Input**: Design documents from `specs/048-booking-lifecycle/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/](contracts/), [quickstart.md](quickstart.md)

**Tests**: Required (constitution VIII). Write a story's tests first and see them fail.

**Organization**: One phase per user story, in the plan's delivery order: US2, US1, US3, US4, US5, US6. US2 comes before US1, so guests can already be told when a hotel turns staff approval on.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different files, no dependency on an unfinished task
- **[Story]**: the user story in spec.md

Rules for every task: name the hotel in every query, keep the lock order reservation → activity → booking → cancellation request → booking update, run one test run at a time, never edit a shipped migration or weaken an invariant test. All WhatsApp and mail calls in tests are faked.

---

## Phase 1: Setup

- [X] T001 Create branch `048-booking-lifecycle` from `main`, start Postgres with `docker compose -f .postgres/compose.yaml up -d`, and run `composer test` once to confirm a green baseline

---

## Phase 2: Foundational (blocks every story)

- [X] T002 [P] Create `app/Enums/BookingConfirmationMode.php` (`instant`, `staff_approval`), `app/Enums/BookingUpdateKind.php` (`confirmed`, `declined`, `moved`, `cancelled`, `cancelled_on_request`, `reservation_ended`, `cancellation_declined`), `app/Enums/BookingUpdateStatus.php` (`pending`, `sending`, `told`, `not_told`, `superseded`) and `app/Enums/BookingUpdateOutcome.php` (`sending`, `sent`, `failed`, `off`, `window_closed`, `no_address`)
- [X] T003 Create `database/migrations/2026_12_23_000001_add_booking_lifecycle.php` as in data-model.md. `bookings`: `approval_requested_at` and `approval_reminder_at`, timestamptz null, with a partial index on `(hotel_id, approval_reminder_at)` where `approval_reminder_at` is not null. `guests.email_from_chat`: boolean not null default false. Table `booking_updates`: every column of data-model.md, foreign keys cascading from booking and guest, check constraints for `kind`, `status`, `whatsapp` and `email`, index on `batch_id` and on `(booking_id, id)`. Write `down()`; no backfill
- [X] T004 Create `app/Models/BookingUpdate.php` (`BelongsToHotel`, `HasUuids`, enum and date casts, `previous_schedule` as array, no soft delete), with a method giving the `not_told` reason, first match wins: any `failed` → `send_failed`; both `off` → `channels_off`; WhatsApp `window_closed` → `window_closed`; otherwise `no_contact`
- [X] T005 Update `app/Models/Booking.php`: casts for the two new columns (not fillable; only `approval_requested_at` audited), `isAwaitingApproval()` and a matching query scope (`pending` with `approval_requested_at` set), and a `guestUpdate` relation to the newest `booking_updates` row by id that is not `superseded`. Do not use `latestOfMany()`: Postgres has no `max(uuid)`
- [X] T006 [P] Add `BOOKING_SETTINGS_VIEW = 'booking_settings.view'` and `BOOKING_SETTINGS_UPDATE = 'booking_settings.update'` to `app/Enums/Permission.php`, not in `employeeDefaults()`
- [X] T007 Add the hotel-only section `BOOKINGS = 'bookings'` to `app/Support/Settings/SettingsSection.php` with those permissions, and its fields to `app/Support/Settings/SettingsCatalog.php`: `confirmation_mode` (required, one of `instant`, `staff_approval`; default `instant`), `guest_whatsapp_updates` and `guest_email_updates` (required boolean; default `true`), all hotel level and not inheritable. Add the label to `lang/en/settings.php` and `lang/ar/settings.php`
- [X] T008 [P] In `tests/Feature/Core/HotelSettingsControllerTest.php`, add: the section's defaults, a partial change with its audit row, an unknown mode and a non-boolean switch refused with 422, no account-level section
- [X] T009 [P] Add the section to both settings datasets in `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php`
- [X] T010 Run `composer test`, because the migration changes shared setup

**Checkpoint**: the settings can be read and saved; no behaviour has changed.

---

## Phase 3: User Story 2 - Guests know what happened to their booking (P1)

**Goal**: Each confirmation, decline, move and cancellation tells the guest once per allowed channel, and the booking shows the result (FR-008 to FR-022).

**Independent Test**: Confirm, decline, move and cancel a booking of a guest with an open window and an address: one message per channel each. With the window closed and no address, the booking shows "Guest not told".

### Tests (write first, see them fail)

- [X] T011 [P] [US2] Create `tests/Feature/Activities/BookingUpdateRecordTest.php`: one row with the right kind for each change in research.md R4; no row for party, notes, value, links, attended, no-show, import, a repeated click, a rolled-back change or a booking whose last day has passed; a waiting booking gives `declined`, a desk booking `cancelled`, an answered guest request `cancelled_on_request` (set `approval_requested_at` in the test: nothing creates a waiting booking until US1); every case of the table in research.md R6
- [X] T012 [P] [US2] Create `tests/Feature/Activities/SendBookingUpdateJobTest.php`: both channels; closed window; each switch off, both off; no phone, no address; one channel failing; no fallback from a closed window to a switched-off email; `not_told` with each reason; a second run sends nothing; a stale claim resends only unsettled channels and settles one left at `sending` as `failed`; a connection timeout is not retried, a refused call is; an opted-out guest is told; a suspended hotel ends `not_told`; Arabic and English; `guest_note` present and `reason` absent; the WhatsApp text added to the conversation and not marked proactive; audit event `booking.guest_notified`
- [X] T013 [P] [US2] Create `tests/Feature/Activities/BookingUpdateConcurrencyTest.php` in the pattern of `BookingStatusConcurrencyTest.php`: a move recorded on one connection while the job claims on another gives one message with the final details or two in order, never none
- [X] T014 [P] [US2] Create `tests/Feature/Activities/FollowUpBookingsJobTest.php`: a `pending` or `sending` update older than 15 minutes becomes `not_told` with `send_failed`; one channel already `sent` keeps it `told`; a younger one is left alone; its send job run afterwards sends nothing; one hotel failing does not stop the others
- [X] T015 [P] [US2] Create `tests/Feature/Reservations/ReservationEndGuestUpdateTest.php`: a reservation cancelled, marked no-show, deleted or left early sends each guest one message listing only their own bookings; prepaid bookings kept are not listed; an open cancellation request on one of them sends nothing extra
- [X] T016 [P] [US2] Rewrite `tests/Feature/Activities/CancellationOutcomeNoticeTest.php` for the new path: approve and decline each give one update that follows the switches, and `guest_notice_*` stays null on the task
- [X] T017 [P] [US2] In `tests/Feature/Activities/BookingControllerTest.php`, add: `guest_update` on the list, single booking and write responses, with no extra query per row; `guest_note` accepted when cancelling, over 1000 characters refused, refused with any other status

### Implementation

- [X] T018 [P] [US2] Create `lang/en/booking_updates.php` and `lang/ar/booking_updates.php` with a text and an email subject for each kind in contracts/guest-messages.md, and remove the two cancellation texts and subjects from `lang/en/guest_notices.php` and `lang/ar/guest_notices.php`
- [X] T019 [P] [US2] Let `app/Support/Ai/ConversationAppender.php` take the message's meta, keeping today's proactive mark for `SendProactiveMessageJob`
- [X] T020 [US2] Create `app/Services/Bookings/BookingUpdates.php`: record a change with the booking's lock held, skip bookings whose `last_date` is before today in hotel time, supersede unsent rows by the rules of research.md R6, keep `previous_schedule`, and dispatch one `SendBookingUpdateJob` per batch after commit
- [X] T021 [US2] Create `app/Notifications/BookingUpdateNotification.php`, not queued, with the hotel's name as sender, as `GuestRequestNoticeNotification` does
- [X] T022 [US2] Create `app/Jobs/SendBookingUpdateJob.php` as in research.md R5: `realtime` lane, `HasHotel`, `runForHotel()`, timeout under 360 s, skipped when the hotel is suspended, `WithoutOverlapping` on the guest with enough tries for its releases, claim, per-channel results saved around each call, `failed()` settling rows as `not_told`, and a log line with the seconds from the change to the send (SC-002). Add it to `jobs` in `tests/Inventory/entry_points.php` and to the dataset in `tests/Feature/Core/SuspensionJobTest.php`
- [X] T023 [US2] Create `app/Jobs/FollowUpBookingsJob.php` in the pattern of `NotifyOverdueTasksJob` (`default` lane, active and not suspended hotels, `runForHotel()`), settling through `BookingUpdates` the updates left unsettled for 15 minutes (research.md R5). Schedule it every five minutes with `withoutOverlapping()` in `routes/console.php` and list it in `tests/Inventory/entry_points.php`
- [X] T024 [US2] In `app/Services/BookingService.php`, record updates in `confirm()`, `cancel()` (new optional guest note and batch) and `update()` (date, time or activity only), inside their transactions and only when something moved
- [X] T025 [US2] In `app/Services/BookingCancellationService.php`, pass an optional guest note on `approve()` and record `cancellation_declined` with the note on `decline()`
- [X] T026 [US2] In `app/Models/Task.php` and `app/Jobs/SendGuestRequestNoticeJob.php`, stop handling cancellation requests
- [X] T027 [US2] In `app/Services/ReservationBookings.php`, give the bookings cancelled by `end()` one batch per guest with kind `reservation_ended`, dispatched once per batch
- [X] T028 [P] [US2] Add `guest_note` (nullable, string, max 1000; refused unless the status is `cancelled`) to `app/Http/Requests/UpdateBookingStatusRequest.php`, and to `app/Http/Requests/ApproveCancellationRequest.php`
- [X] T029 [US2] Pass the note through `app/Http/Controllers/Activities/BookingController.php` and `BookingCancellationRequestController.php`, load `guestUpdate` for the list, single and write responses, and output `guest_update` in `app/Http/Resources/BookingResource.php` as in contracts/tenant-api.md, showing `pending` as `sending`
- [X] T030 [US2] Add `guest_note` to `app/Ai/Tools/UpdateBookingStatusTool.php` and `app/Ai/Tools/DecideBookingCancellationTool.php`, with the note in both confirmation texts, and cover it in `tests/Feature/AiPlatform/AdminWriteToolsTest.php`
- [X] T031 [US2] Add to `tests/Feature/Invariants/TenantIsolationTest.php` a case that another hotel never sees a booking's updates
- [X] T032 [US2] Run the Activities, Reservations, Concierge, Core, AiPlatform and Invariants folders, one after another

**Checkpoint**: guests are told about every staff change, and staff see who was not told.

---

## Phase 4: User Story 1 - The hotel chooses how bookings are confirmed (P1)

**Goal**: Concierge bookings are confirmed at once or wait for staff, as the hotel chose, and the guest is told which (FR-001 to FR-007).

**Independent Test**: Book in chat under each setting. One is confirmed; the other waits, holds its places, and the answer says staff will confirm.

### Tests (write first, see them fail)

- [X] T033 [P] [US1] Create `tests/Feature/Concierge/ConciergeConfirmationModeTest.php`: instant by default, with `confirmed_at`, no guest update and audit event `booking.auto_confirmed`; `staff_approval` waits and holds places; free text waits in both modes; no places means no booking; changing the setting leaves waiting bookings alone; a repeated catalogue or free-text request returns the first booking; the tool's answer never calls a waiting booking confirmed
- [X] T034 [P] [US1] In `tests/Feature/Concierge/WhatsAppWebhookTest.php`, add for an instantly confirmed booking: the reply never sent, generation failing after the booking, a worker that died after it, and a guardrail replacing the reply each give one `confirmed` update; a repeated failure gives no second one; a reply that was sent or only repaired gives none; a waiting booking gives none
- [X] T035 [P] [US1] In `tests/Feature/Activities/BookingControllerTest.php`, add: `awaiting_approval` in the body; the list filter with `1` and `0`; a desk booking is never waiting, even with `channel: whatsapp`; a waiting booking past its start stays pending and still holds its places

### Implementation

- [X] T036 [US1] In `app/Services/BookingService.php` `create()`, add `from_concierge`: read the hotel's mode; save a catalogue booking in instant mode as confirmed with the audit event; save any other as pending with `approval_requested_at`. Extend `repeatedAiBooking()` to free text by guest, name, schedule and party (research.md R12)
- [X] T037 [US1] In `app/Ai/Tools/CreateBookingTool.php`, send `from_concierge` instead of a status and word the answer from the saved booking, as in contracts/ai-tools.md
- [X] T038 [US1] Add `replyLost()` to `app/Services/Bookings/BookingUpdates.php`, let `app/Ai/Agents/GuestConciergeAgent.php` flag a replaced reply in `handOver()`, and call it from the three places in `app/Jobs/ProcessInboundWhatsAppMessageJob.php` named in research.md R1. A failure in it never stops the reply
- [X] T039 [P] [US1] Add `awaiting_approval` to `app/Ai/Tools/GetOwnBookingsTool.php`
- [X] T040 [P] [US1] Add the rule that a waiting booking is never called confirmed to `app/Ai/Prompts/Concierge/Sections/RequestsBookingsEscalation.php`
- [X] T041 [US1] Add the `awaiting_approval` filter (nullable boolean) to `app/Http/Requests/BookingIndexRequest.php` and the list query in `app/Http/Controllers/Activities/BookingController.php`, so the export has it too, and output `awaiting_approval` and `approval_requested_at` in `app/Http/Resources/BookingResource.php`
- [X] T042 [US1] Run the Activities, Concierge, Recommendations and AiPlatform folders. Correct only tests that expected a concierge booking to be pending

**Checkpoint**: both modes work. Do not release without US3: with approval on, staff are not told yet.

---

## Phase 5: User Story 3 - Staff know a booking came in (P1)

**Goal**: Permitted staff hear about each concierge booking, and once more if it still waits (FR-023 to FR-026).

**Independent Test**: With approval on, book in chat: permitted staff get a notice. After 6 hours without an answer, exactly one reminder.

### Tests (write first, see them fail)

- [X] T043 [P] [US3] Create `tests/Feature/Activities/ConciergeBookingNoticeTest.php`: `booking.approval_needed` in the app and by email; `booking.concierge_confirmed` in the app, by email only for a user who chose it; one notice for a repeated request; none for desk bookings or imports; nobody without `bookings.update_status` and nobody of another hotel; a failed notice leaves the booking saved
- [X] T044 [P] [US3] Extend `tests/Feature/Activities/FollowUpBookingsJobTest.php` with the reminder: due after 6 hours; halfway to the start when sooner; 6 hours with no date or a start already passed; recalculated when the booking moves; sent once over several runs, also for staff hired later; none after an answer; suspended and inactive hotels skipped

### Implementation

- [X] T045 [US3] Add `BOOKING_APPROVAL_NEEDED = 'booking.approval_needed'` and `BOOKING_CONCIERGE_CONFIRMED = 'booking.concierge_confirmed'` to `app/Enums/NotificationKind.php`: permission `BOOKINGS_UPDATE_STATUS`, app and email, email default on for the first and off for the second. Add their texts and the reminder's to `lang/en/notifications.php` and `lang/ar/notifications.php`
- [X] T046 [US3] Create `app/Notifications/ConciergeBookingNotification.php` with `RoutedByKind`, for both kinds and the reminder, linking to `bookings` and storing `reminder: true` on a reminder
- [X] T047 [US3] In `app/Services/CreationNotificationService.php`, add the notice and the reminder with receipt subjects `booking:{id}` and `booking:{id}:reminder`, and send the notice from `BookingService::create()` only for a newly saved concierge booking
- [X] T048 [US3] In `app/Services/BookingService.php`, set `approval_reminder_at` by the rule in research.md R9, recalculate it when a waiting booking moves and the reminder is not sent, clear it when the booking leaves pending, and add a method that claims a due reminder once
- [X] T049 [US3] Send the due reminders from `app/Jobs/FollowUpBookingsJob.php`, claiming each one before its notice goes out
- [X] T050 [US3] Run the Activities, Concierge, Core and Invariants folders

**Checkpoint**: US1 and US3 can be released together. This completes the P1 stories.

---

## Phase 6: User Story 4 - Staff see which bookings an activity change affects (P2)

**Goal**: Closing, deactivating, deleting or shrinking an activity lists the bookings that no longer fit, and changes none (FR-027 to FR-030).

**Independent Test**: Close an activity for one of two booked days. Only that day's bookings are listed, and none has changed.

### Tests (write first, see them fail)

- [X] T051 [P] [US4] Create `tests/Feature/Activities/ActivityBookingsImpactTest.php`: deactivated and deleted; closure dates, season, weekday closed, hours that leave a start outside; capacity cut with each day over, by how many, and all that day's live bookings; a multi-day booking; past, attended and cancelled bookings never listed; a rename, a raised capacity, or an activity already over by override lists nothing; no booking changed and no `booking_updates` row
- [X] T052 [P] [US4] In `tests/Feature/Activities/ActivityControllerTest.php`, add: `affected_bookings` present only when a relevant field changed; the delete body; the count only without `bookings.view`; another hotel's bookings never listed
- [X] T053 [P] [US4] In `tests/Feature/Activities/BookingCapacityConcurrencyTest.php`, add on two connections: a booking saved while its activity is closed is listed or refused

### Implementation

- [X] T054 [P] [US4] Create `app/Support/Activities/ActivityImpact.php`: closed bookings, days over capacity, and the number of different bookings
- [X] T055 [US4] Make the closed-day and opening-hours rules of `app/Services/ActivityAvailabilityService.php` usable from another service without changing what they decide
- [X] T056 [US4] Create `app/Services/ActivityBookings.php` with `noLongerFitting()`, checking only the rules the edit touched (research.md R10)
- [X] T057 [US4] Create `app/Http/Resources/ActivityImpactResource.php` as in contracts/tenant-api.md, reduced to `count` without `bookings.view`
- [X] T058 [US4] In `app/Http/Controllers/Activities/ActivityController.php`, save and check in one transaction in `update()` and `destroy()`, and return `affected_bookings`
- [X] T059 [US4] Run the Activities folder

**Checkpoint**: staff see the affected bookings right after the change.

---

## Phase 7: User Story 5 - Guests can give an email address in chat (P3)

**Goal**: The concierge may ask once for an address, saves a valid one, and never lets it identify the guest (FR-031 to FR-033).

**Independent Test**: Book with no address on file. The question is suggested once, the booking stands either way, and a valid address is saved.

### Tests (write first, see them fail)

- [X] T060 [P] [US5] Create `tests/Feature/Concierge/SaveGuestEmailToolTest.php`: valid, invalid and over 255 characters; refused when one is on file, also from a stale copy; offered only with email updates on and no address; audited as the Concierge; the booking tool suggests asking once in 24 hours and never when it should not; the answer never says whether the address is known
- [X] T061 [P] [US5] In `tests/Feature/Concierge/GuestIdentityServiceTest.php`, add: a guest who typed someone else's address in chat is not matched when that person's reservation is created, does not block it, and is not matched by the import; staff changing the address clears `email_from_chat` and it identifies again

### Implementation

- [X] T062 [US5] In `app/Services/GuestIdentityService.php`, ignore the email in `computeIdentityHash()` while `email_from_chat` is true. In `app/Models/Guest.php`, cast the flag (not fillable) and clear it before the hash is computed whenever `email` changes any other way. This must be done before T063
- [X] T063 [US5] Create `app/Ai/Tools/SaveGuestEmailTool.php` as in contracts/ai-tools.md, saving on the locked guest row
- [X] T064 [US5] Add the tool to `allTools()` and its offer rule to `app/Ai/Agents/GuestConciergeAgent.php`, with the facts it needs in the turn state, and update `tests/Inventory/ai_tools.php` only if `AiToolInventoryTest` asks for it
- [X] T065 [US5] Add the once-in-24-hours suggestion to `app/Ai/Tools/CreateBookingTool.php` and the asking rule to `app/Ai/Prompts/Concierge/Sections/RequestsBookingsEscalation.php`
- [X] T066 [P] [US5] Output `email_from_chat` in `app/Http/Resources/GuestResource.php`
- [X] T067 [US5] Run the Concierge, Reservations, ImportExport and Invariants folders

**Checkpoint**: every backend story is done.

---

## Phase 8: User Story 6 - No "Book" button for guests who are not coming (P3)

**Goal**: No dead-end button on recommendations of a cancelled or no-show reservation (FR-034).

**Independent Test**: Open the recommendations of an active, a cancelled and a no-show reservation. Only the active one offers "Book".

- [X] T068 [US6] Check that `tests/Feature/Activities/BookingGuestLinkTest.php` proves the backend refuses a booking on a cancelled or no-show reservation, and add the case if it is missing. The button itself is a frontend change, handed over in T074

---

## Phase 9: Polish and cross-cutting

- [X] T069 [P] Update `docs/activity-api-documentation.md`, `docs/booking-entity-documentation.md` and `docs/reservations-api-documentation.md`: waiting bookings, `guest_update`, `guest_note`, filter, affected bookings, combined message
- [X] T070 [P] Update `docs/settings-api-documentation.md` (section `bookings`), `docs/staff-roles-api-documentation.md` (the two permissions), `docs/notifications-api-documentation.md` (the two kinds) and `docs/guest-api-documentation.md` (`email_from_chat`)
- [X] T071 [P] Add a short paragraph to `CLAUDE.md`, beside the one on staff notices: guest messages about a booking are recorded only through `BookingUpdates`, in the transaction of the change; the two switches never act as each other's fallback; only `BookingService` decides whether a concierge booking is confirmed; an address from chat never identifies a guest
- [X] T072 [P] Add evaluation cases in `evals/cases/concierge/`: a waiting booking is not called confirmed; the email question is asked once and never blocks the booking. Check their format with the existing `tests/Feature/AiPlatform/Eval*Test.php`, which make no model calls
- [X] T073 Write `docs/latest-changes-<date>.md` for the day of the work, with a new section if the file exists: breaking changes first (`guest_notice_*` on cancellation tasks, the activity delete body, concierge bookings confirmed by default)
- [X] T074 (Files written 2026-12-22; not sent, waiting for the owner) Write the frontend handoff from the "Frontend work" list in `specs/048-booking-lifecycle/contracts/tenant-api.md` with the `frontend-apply-changes` skill. For US6 it says: `RecommendationsSection.tsx` in `D:\ecosystem-frontend\src\components\reservations\` gets the reservation's status from `ReservationModal.tsx` and hides "Book" for `cancelled` and `no_show`. Ask the owner before sending it to a frontend session
- [X] T075 Run the `/simplify` skill on the changed code and apply its fixes
- [X] T076 Check every row of the scenario table and the concurrency list in `specs/048-booking-lifecycle/quickstart.md` against a passing test, and add any that is missing
- [X] T077 Run `./vendor/bin/pint`, then `composer test`. Fix failures in the changed code and report any others
- [ ] T078 (Not run: the owner declined it on 2026-12-22) Only with the owner's approval, because it makes paid model calls: run `php artisan eval:compare` against `evals/baselines/` and report the booking cases

---

## Dependencies & Execution Order

```text
Setup → Foundational → US2 → US1 → US3 → US4 → US5 → US6 → Polish
```

| Story | Really needs | Why |
|---|---|---|
| US2 | Foundational | |
| US1 | Foundational | placed after US2, so a guest who waits is told the answer |
| US3 | US1 | a booking must be able to wait |
| US4 | Foundational | shares only `ActivityAvailabilityService` with the booking code |
| US5 | US2, US1 | the address is for updates; the question is part of the booking tool's answer |
| US6 | nothing | the button is changed in the frontend, through T074 |

`app/Services/BookingService.php` is edited in US2, US1 and US3, `CreateBookingTool.php` in US1 and US5, and `BookingResource.php` in US2 and US1, so do those stories one after another.

T035 extends the file T017 extends. T044 extends the file T014 creates, and T049 the job T023 creates. T061 and T062 must be finished before T063: until then an address from chat would identify a guest.

### Parallel opportunities

- Test tasks within one story are in different files and can be written together.
- US4 can be built beside US1 or US3.
- Test **runs** are never parallel on this machine: they share the worker databases.

```text
Foundational together: T002, T006        then T003 → T004 → T005, and T007 → T008, T009
US2 together:          T011 to T017      then T018, T019, T028 beside T020
US1 together:          T033, T034, T035 then T039, T040 beside T036
US3 together:          T043, T044
US4 together:          T051, T052, T053, T054
US5 together:          T060, T061        then T066 beside T063
Polish together:       T069, T070, T071, T072
```

---

## Implementation Strategy

**MVP**: Phases 1 to 3 (T001 to T032). Guests are told about every change staff make, which is the largest gap today, and nothing else changes.

**Then**: US1 and US3 are released together (T033 to T050). After T036 every hotel's concierge bookings are confirmed instantly by default, which is the owner's decision but a visible change.

**After that**: US4, US5 and US6 can each ship on their own.

Stop at each checkpoint with its folders green. Commit only when the owner asks.
