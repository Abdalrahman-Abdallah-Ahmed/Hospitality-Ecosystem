# Research: Activity Booking Bug Fixes

Findings come from the code on `main` (761945a). No open questions remain.

## R1. Refusing activities the Concierge failed to identify (B1)

**Finding**: `CreateBookingTool::resolveActivity()` returns null for an unknown, deleted or
other-hotel id. With an `item_name` present the tool then books free text, and
`BookingService::create()` skips every check when there is no activity. An id that is not a UUID
reaches Postgres as a query error.

**Decision**: In `CreateBookingTool`, an `activity_id` that is given but not found (or not a UUID)
is refused. With no id, `item_name` is compared with the hotel's activities, ignoring case and
repeated spaces; a match is refused and the reply gives that activity's id.

**Rationale**: Only the Concierge can turn a catalogue booking into free text by accident. The
Admin AI already requires a catalogue activity, and staff choose free text on purpose.

**Alternatives**: Match names in `BookingService`: it would also refuse deliberate staff entries.
Partial matching: it would block real free-text requests.

## R2. Explicit party size (B10)

**Decision**: `pax` becomes required in the schema of `CreateBookingTool` and
`CreateActivityBookingTool`, and `handle()` refuses a missing value or one below 1. The Concierge
prompt section adds the number of people to what must be settled before booking. The desk endpoint
keeps its default of 1.

**Rationale**: A schema alone does not bind the model, so the check is in code (constitution V).

## R3. Start times that have passed (B4)

**Decision**: Add `ActivityUnavailableReason::PAST_TIME`, never overridable, checked in
`ActivityAvailabilityService` after the opening-hours rule. The default is strict: a start before
the hotel's current minute is refused. `takeStaffBooking()` and `update()` pass `allowLateStart`,
which accepts it while the window containing it is still open. An activity with no hours counts as
open all day, so staff may enter an earlier time today.

A day whose windows have all ended is reported with `past: true` and reason `past_time`, so every
reader that already hides past dates hides it.

**Rationale**: The Admin AI and the Concierge are both recorded as an AI actor, so the actor cannot
tell them apart. The calling path can.

## R4. Bookings of a reservation that ends (B2)

**Finding**: No reservation code touches bookings. A reservation ends in these places:

| Event | Where |
|---|---|
| Cancelled (screen, Admin AI) | `ReservationCreator::update()` |
| No-show, whole or last room | `NoShowService::becomeNoShow()` |
| Last room checked out (also the deprecated status edit) | `StayLifecycleService::checkOutStays()` |
| Deleted | `ReservationCreator::delete()` |

**Decision**: One new service, `App\Services\ReservationBookings`, called inside those existing
transactions:

- `affectedBy(Reservation, BookingEndCause, ?array $stayIds)`: the preview. It writes nothing.
  Given some of the rooms, it returns empty lists unless the action on all of them together ends
  the reservation. The Admin AI can check out several rooms in one call.
- `end(Reservation, BookingEndCause)`: cancels through `BookingService::cancel()`.
- `needingAttention(...)`: bookings to report after an undo, a reactivation or a date change.

Preview and action share one selection query, so they cannot disagree. It takes live bookings
linked by `reservation_id` or by `stay_id` of any of its stays:

| Cause | Selected |
|---|---|
| Cancelled, no-show, deleted | last day (`last_date`) today or later in hotel time, or with no date |
| Early check-out | first day (`scheduled_date`) after today, only when today is before the planned departure |

Prepaid ones go to `kept_prepaid` and are not changed.

**Deletion** (FR-032) ends a reservation as finally as cancelling and would leave the same places
held, so it follows the same rule. It also deletes the stays, so the bookings are selected before
anything is deleted.

**Undo**: the cancelled booking stores its cause (`cancellation_cause`). Undoing a no-show or
reactivating a cancelled reservation lists the bookings with that cause whose last day is today or
later.

**Alternatives**: A model observer on `Reservation`: it runs on imports and cannot return the list
to the caller. A queued job: it would break "succeed or fail together" (FR-008).

## R5. Locking and lock order (B3)

**Finding**: `BookingService::moveTo()` decides from the instance the caller loaded.
`BookingCancellationService::approve()` and `decline()` lock the request task and then change the
booking.

**Decision**: Every status change runs in a transaction that locks and re-reads the booking row,
then decides. The one lock order is:

    reservation → activity → booking → cancellation request

Consequences:

- `approve()` and `decline()` lock the booking before the task. Otherwise they deadlock with a
  direct cancel, which now locks the booking first.
- `create()` takes a shared lock on the reservation before the activity lock, and `update()` does
  so when the link changes. This also closes a race: a booking being saved while its reservation
  is cancelled would otherwise survive the cancellation.
- After that lock, a cancelled or no-show reservation is refused as a link (FR-033). Imports skip this,
  since they record history.
- Several bookings are locked in id order.

**Alternatives**: An `UPDATE … WHERE status IN (…)`: safe for one row, but it bypasses the audit
events that model updates write. Optimistic version numbers: a new pattern for a solved problem.

## R6. Attendance dates (B9)

**Decision**: `realise()` and `markNoShow()` refuse a booking whose `scheduled_date` is after the
hotel's today. An attendance time must not be in the future or on a day before the booking.
A time with no offset is read as hotel time, as `scheduled_for` already is (today it is read as
UTC). Undated bookings have no date check.

## R7. Booking value (B5, B6)

**Decision**:

- `activities.price_basis`: `per_person` (default) or `per_booking`.
- A booking stores `unit_price`, `price_basis` and `value_entered`. `BookingService` alone
  calculates `expected_value`; callers pass one only when a person typed it.
- A calculated value is always in the currency of the activity's price. A submitted currency counts
  only with a typed value or a booking outside the catalogue.
- Party change: recalculate from the booking's own price, unless the value was entered.
- Activity change: take the new activity's price, basis and currency, and drop an entered value
  unless the same edit sends one.
- Sending `expected_value: null` returns a catalogue booking to the calculated value.
- Moving to free text keeps the amount and marks it as entered.
- A value too large for the column is a validation error.
- Payment type never changes the value (clarified: included activities count at full price).

`RecommendationOutcomeService` gets one method that copies the booking's value and currency to its
`booked` outcome after an edit. The outcome itself does not change, so
`RecommendationOutcomeObserver` records nothing extra.

**Existing bookings**: no backfill, because there is no production data. A booking without
`unit_price` takes the activity's current price the first time it is recalculated.

**Alternatives**: Calculate when read: a later price change would alter old bookings (FR-017).

## R8. Reminders after a reschedule (B7)

**Finding**: `proactive_messages` is unique per hotel, guest, trigger and `event_key`, the key is
`booking:{id}`, and rows are written with insert-or-ignore. A booking gets one row, ever.

**Decision**: The key becomes `booking:{id}:{start as Unix time}`. A new schedule gets its own row.
When a reminder is about to be sent, `ProactiveGuardrails` compares its key with the booking's
current one and skips it with the new reason `booking_rescheduled` if they differ. The key is built
in one method used by both. The text is filled from the booking when it is sent, so a change of
activity at the same time needs no new row.

**Rationale**: `SendProactiveMessageJob` stays the only writer of a message's outcome, and rows
are never deleted.

**Accepted limit**: if a booking moves away, its old reminder comes due and is skipped, and the
booking then moves back to the old time, no new reminder is sent (FR-024, SC-006).

## R9. The right guest (B8)

**Decision**: `BookingService` checks that the booking's guest is the reservation's primary guest,
is on its guest list, or is the guest of one of its stays. A stay is checked through its
reservation. It applies in `takeStaffBooking()`, and in `update()` only when a link is sent, so
notes on an old booking can still be edited.

## R10. Telling staff (FR-009, FR-010, FR-031)

**Decision**: One block, `activity_bookings`, with `cancelled`, `kept_prepaid` and
`needs_attention`, is added to the responses that end, restore or re-date a reservation. A new
read endpoint gives the preview. It is authorized by the ability for the action being previewed,
so no permission is added. The three Admin AI tools add the bookings to their confirmation text
(English and Arabic) and to their result.

The block shows only what is needed to recognise a booking: no guest details and no value.

## R11. Guest messages

**Finding**: `Task` already sends the guest a notice when a cancellation request is resolved.

**Decision**: Leave it. A guest with an open request gets the existing "cancelled" notice when the
reservation ends. No new guest message is added.

## R12. AI evaluation

Both booking tools and one Concierge prompt section change, so the project rule is to run
`eval:compare` against `evals/baselines/`. It makes paid model calls, so it is a separate task
that runs only with the owner's approval.
