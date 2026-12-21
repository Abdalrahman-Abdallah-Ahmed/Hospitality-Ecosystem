# Feature Specification: Activity Booking Bug Fixes

**Feature Branch**: `046-booking-bug-fixes`

**Created**: 2026-12-21

**Status**: Draft

**Input**: User description: "need to fix all the mentioned bugs" (the ten activity booking bugs found in the module review of 2026-12-21)

## Overview

A review of activity bookings (built in spec 006) found ten bugs. This feature fixes them
without changing how booking works overall.

| # | Bug today | Story |
|---|---|---|
| B1 | The Concierge can book an activity it failed to identify as free text, skipping every availability check | 1 |
| B2 | Cancelling a reservation leaves its activity bookings holding places | 2 |
| B3 | Two staff actions at the same moment can revive a cancelled booking | 3 |
| B4 | A start time that has already passed today can be booked | 1 |
| B5 | Moving a booking to another activity keeps the old activity's price and currency | 4 |
| B6 | A booking's value ignores the party size, and nothing says what the price covers | 4 |
| B7 | A reminder keeps its old time when the booking is rescheduled | 5 |
| B8 | Staff can link a booking to another guest's reservation or stay | 6 |
| B9 | A booking can be marked attended before its date | 3 |
| B10 | The AI books one place when nobody said how many people are coming | 1 |

**Terms**:

- *Catalogue booking*: a booking for an activity in the hotel's catalogue. A *free-text
  booking* names something that is not in the catalogue.
- *Live booking*: a booking that is pending or confirmed.
- *Price basis*: whether an activity's price is per person or per booking.
- *Booking value*: the amount the booking is expected to bring in at full
  price. It is not a payment, and an included activity has a value too.
- *Guest Concierge*: the AI that talks to guests. *Admin AI*: the AI that acts for staff.
- *Prepaid booking*: a booking marked as already paid for before the activity.
- *Hotel time*: the date and time in the hotel's own timezone.

**Out of scope**: capacity per time slot, automatic expiry of pending bookings, limits on
party size, new staff or guest messages about bookings, warnings when an activity change
affects bookings, booking cutoffs, cancellation deadlines, waitlists, hours past midnight,
guest requests to change a booking, and how cancelled bookings count in the conversion
report.

## Clarifications

### Session 2026-12-21

- Q: When a reservation is cancelled, marked no-show or ends early, what happens to the
  guest's upcoming activity bookings? → A: They are cancelled automatically, and staff see
  which ones. Prepaid bookings are the exception (see below).
- Q: Which price basis do existing activities, and new ones where nobody chooses, get? → A:
  Per person.
- Q: Are prepaid activity bookings also cancelled automatically in those cases? → A: No. They
  stay live, keep their places, and are listed for staff to decide.
- Q: When staff book for a guest without picking a reservation, does the system link one by
  itself? → A: No, never. An unlinked booking is not affected when a reservation is
  cancelled, marked no-show or ends early; staff cancel it by hand.
- Q: Are staff told which bookings will be cancelled before they act? → A: Yes. They can see
  the affected bookings before and get the list after, with no extra confirmation step.
- Q: What is the value of a booking whose activity is included in the guest's package? → A:
  The full price, calculated like any other booking.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - The AI books only what is really available (Priority: P1)

A guest asks the Concierge for an activity. The booking is made only for an activity the
hotel really offers, at a time still ahead, and for the number of people the guest gave.

**Why this priority**: These bugs oversell activities or hold the wrong number of places,
and the guest finds out on arrival.

**Independent Test**: Ask the Concierge to book with an unknown activity, with a time that
has passed, and without a party size. No booking is made in any case, and the reply says
what is missing or wrong.

**Acceptance Scenarios**:

1. **Given** an activity reference that matches nothing in the hotel's catalogue, **When**
   the Concierge books with it and also gives a name, **Then** no booking is made and the
   Concierge is told to look the activity up again.
2. **Given** a fully booked catalogue activity, **When** the Concierge books it by name
   only, as if it were free text, **Then** no booking is made and it is told to book the
   catalogue activity.
3. **Given** a request that is truly not in the catalogue, **When** the Concierge books it
   as free text for a stated number of people, **Then** the booking is made as today.
4. **Given** it is 17:00 at the hotel and an activity ran 10:00–12:00, **When** anyone books
   it for today at 10:00, **Then** the booking is refused because the time has passed.
5. **Given** it is 10:05 and the 10:00–12:00 window is still open, **When** staff book a
   walk-up for 10:00, **Then** it is accepted. **When** the Concierge does the same,
   **Then** it is refused.
6. **Given** the guest has not said how many people are coming, **When** the Guest Concierge
   or the Admin AI tries to book, **Then** no booking is made and it asks for the number.
7. **Given** all of today's windows have ended, **When** availability is looked up or nearby
   dates are suggested, **Then** today is not offered as bookable.

---

### User Story 2 - Places are freed when the guest is not coming (Priority: P1)

A guest cancels their hotel reservation, never arrives, or leaves early. Their upcoming
activity bookings no longer take places from other guests.

**Why this priority**: Places held for absent guests are lost sales, and staff prepare for
people who will not come.

**Independent Test**: Give a reservation two upcoming bookings, cancel the reservation, and
check that both bookings are cancelled and the places can be booked again.

**Acceptance Scenarios**:

1. **Given** a reservation with live upcoming activity bookings, none prepaid, **When** the reservation is
   cancelled, **Then** those bookings are cancelled automatically, their places are free
   again, and staff see the list of cancelled bookings.
2. **Given** a reservation marked as a no-show, **Then** its live upcoming bookings are
   cancelled the same way.
3. **Given** a guest who checks out of their last room before the planned departure,
   **Then** live bookings that start after the check-out day are cancelled the same way,
   and bookings on the check-out day stay as they are.
4. **Given** a reservation with several rooms, **When** only one room is cancelled, marked
   no-show or checked out, **Then** no activity booking changes.
5. **Given** the reservation has attended or already cancelled bookings, **Then** those do
   not change.
6. **Given** the reservation change fails, **Then** none of its activity bookings change.
7. **Given** one of the upcoming bookings is prepaid, **When** the reservation is cancelled,
   marked no-show or ends early, **Then** that booking stays live and keeps its places, and
   staff see it listed separately as needing a decision.
8. **Given** a reservation with upcoming activity bookings, **When** staff are about to cancel
   it, mark it no-show or check out its last room early, **Then** they can see which bookings
   will be cancelled and which prepaid ones kept, before anything changes.
9. **Given** staff did not look at that list first, **When** they make the change, **Then** it
   goes through without an extra step and the result lists the bookings.

---

### User Story 3 - A booking's status can be trusted (Priority: P1)

Staff rely on a cancelled booking staying cancelled and on attendance being real.

**Why this priority**: A revived booking holds places nobody wants, and false attendance
spoils the hotel's reports.

**Independent Test**: Send a confirm and a cancel for the same booking at the same moment
and check that it ends up cancelled. Try to mark next week's booking attended and check
that it is refused.

**Acceptance Scenarios**:

1. **Given** a pending booking, **When** one person cancels it while another confirms it,
   **Then** it ends cancelled, whichever request arrives first.
2. **Given** a booking was cancelled after a colleague opened it, **When** the colleague
   confirms or edits it, **Then** the change is refused and they are told it is cancelled.
3. **Given** a booking dated tomorrow in hotel time, **When** staff or the Admin AI mark it
   attended or no-show, **Then** it is refused because the date has not come.
4. **Given** a booking dated today, **When** staff mark it attended, **Then** it is accepted.
5. **Given** an attendance time that is in the future or before the booking's date, **When**
   staff submit it, **Then** it is refused.
6. **Given** two staff mark the same booking attended at once, **Then** it is recorded and
   counted once.

---

### User Story 4 - A booking shows the right value (Priority: P2)

An admin says whether an activity's price is per person or per booking. Every booking then
shows the correct value for its activity and party, including after a change.

**Why this priority**: Wrong values mislead guests, staff and reports, but do not stop a
guest from taking part.

**Independent Test**: Book 3 people on a $40 per-person activity and check the value is
$120. Change the party to 2 and check it is $80. Move the booking to a $90 per-booking
activity and check it is $90.

**Acceptance Scenarios**:

1. **Given** a $40 activity priced per person, **When** 3 people are booked, **Then** the
   booking value is $120.
2. **Given** a $90 activity priced per booking, **When** 3 people are booked, **Then** the
   booking value is $90.
3. **Given** a booking for 3 people at $40 each, **When** the party becomes 2, **Then** the
   value becomes $80, even if the activity's price has changed since.
4. **Given** a booking moved to an activity with another price or currency, **Then** it takes
   the new activity's price, price basis and currency.
5. **Given** staff entered a value by hand, **When** only the party, date or notes change,
   **Then** the entered value is kept.
6. **Given** a guest asks the Concierge for a price, **Then** the answer says whether it is
   per person or per booking.
7. **Given** a booking credited to a recommendation, **When** its value changes, **Then** the
   recommendation's reported value matches the booking.
8. **Given** a $40 per-person activity included in the guest's package, **When** 3 people are
   booked, **Then** the booking value is $120, and the booking is still shown as included.

---

### User Story 5 - Reminders follow the booking (Priority: P2)

A guest whose activity was moved is reminded at the right time for the new date.

**Why this priority**: A reminder with the wrong timing can make a guest miss the activity,
but it only affects rescheduled bookings.

**Independent Test**: Schedule a reminder, move the booking, and check that one reminder is
sent, at the time that suits the new schedule.

**Acceptance Scenarios**:

1. **Given** a reminder waiting to be sent, **When** the booking moves to another date or
   time, **Then** the old reminder is not sent and one is sent for the new schedule.
2. **Given** a reminder already sent, **When** the booking then moves to a new date or time,
   **Then** the guest gets one reminder for the new schedule.
3. **Given** only the party or notes change, **Then** the guest gets no extra reminder.
4. **Given** the booking moves so close that the reminder time has passed, **Then** the
   existing rules on late reminders decide whether one is sent.

---

### User Story 6 - A booking belongs to the right guest (Priority: P2)

When staff link a booking to a reservation or stay, it must be one the guest is part of.

**Why this priority**: A wrong link shows one guest's plans under another guest and, with
Story 2, could cancel the wrong person's booking.

**Independent Test**: Try to book for one guest using another guest's reservation and check
it is refused.

**Acceptance Scenarios**:

1. **Given** a reservation the guest is not part of, **When** staff or the Admin AI create a
   booking with it, **Then** it is refused and nothing is saved.
2. **Given** a guest who is a named companion on a reservation, **When** staff book for them
   with it, **Then** it is accepted.
3. **Given** a live booking, **When** staff edit it to link another guest's reservation or
   stay, **Then** it is refused.
4. **Given** a walk-up guest with no reservation, **When** staff book without a link,
   **Then** it is accepted as today.
5. **Given** a guest who has a reservation, **When** staff book without choosing it, **Then**
   the booking is saved with no link.
6. **Given** a cancelled or no-show reservation, **When** staff book with it, **Then** it is
   refused.

### Edge Cases

- **No-show undone**: activity bookings already cancelled because of it stay cancelled, and
  staff are told which ones, because the places may have been sold since.
- **Unlinked booking**: when the guest's reservation is cancelled, marked no-show or ends
  early, a booking with no link to it stays live until staff cancel it.
- **Reservation dates changed**: bookings outside the new dates are kept. Staff are told
  which ones.
- **Multi-day activity under way when the reservation is cancelled or marked no-show**: it is
  cancelled, because its remaining days still hold places.
- **Multi-day activity under way at early check-out**: it is kept, because it started on or
  before the check-out day.
- **Booking saved while its reservation is being cancelled**: it is refused, or cancelled with
  the reservation (a prepaid one is kept and listed, as in FR-029).
- **Open cancellation request**: when the booking is cancelled with its reservation, the
  request is closed as approved.
- **No opening hours**: an activity open all day can be booked for today with a date alone.
- **Booking without a date**: a free-text booking with no date can be marked attended or
  no-show at any time.
- **Booking without a date on early check-out**: it is kept, because it holds no places and
  nothing shows it falls after the guest left.
- **Activity with no price**: the booking value is zero, whatever the party size.
- **Imported bookings**: past dates are still accepted, and the value follows the price
  basis unless the file gives one.
- **Similar names**: only a full match, ignoring capitals and extra spaces, counts as naming
  a catalogue activity.

## Requirements *(mandatory)*

### Functional Requirements

**Booking through AI and past times (B1, B4, B10)**

- **FR-001**: The system MUST refuse a Concierge booking whose activity reference does not
  match an activity the hotel offers, even when a name is also given.
- **FR-002**: The system MUST refuse a free-text Concierge booking whose name fully matches
  an activity in the hotel's catalogue, and point to that activity.
- **FR-003**: The system MUST refuse a booking for today when its start time has passed in
  hotel time. For staff and the Admin AI, a passed start time is still accepted while the
  opening window it falls in is open.
- **FR-004**: Availability lookups and suggested dates MUST NOT present today as bookable
  once all its opening windows have ended.
- **FR-005**: The Guest Concierge and the Admin AI MUST NOT create a booking without an
  explicit party size of at least 1. They MUST ask for it when it is missing.

**Guests who are not coming (B2)**

- **FR-006**: When a whole reservation is cancelled or marked no-show, the system MUST
  cancel its live bookings whose last day is today or later, and those with no date, with a
  reason that names the reservation change. Prepaid bookings are kept (FR-029).
- **FR-007**: When the last room of a reservation is checked out early, the system MUST
  cancel live bookings that start after the check-out day, with a reason that names the early
  check-out. Prepaid bookings are kept (FR-029).
- **FR-008**: FR-006 and FR-007 MUST cover bookings linked to the reservation directly or
  through any of its stays, and MUST succeed or fail together with the reservation change.
- **FR-009**: The person making the reservation change MUST be told which activity bookings
  were cancelled and which prepaid ones were kept. This MUST NOT need a separate booking permission.
- **FR-010**: When a no-show is undone or reservation dates change, the system MUST tell
  staff which activity bookings need attention, and MUST NOT change them. The same applies when
  a cancelled reservation is made active again.
- **FR-029**: The system MUST NOT cancel a prepaid booking automatically. It MUST keep the
  booking live and its places held, and list it for staff to cancel or keep.
- **FR-031**: Before one of these reservation changes, staff MUST be able to see which
  activity bookings it would cancel and which it would keep. Looking MUST change nothing and
  MUST NOT be required. When the Admin AI asks for confirmation of such a change, it MUST name
  the affected bookings.
- **FR-032**: Deleting a reservation MUST have the same effect on its activity bookings as
  cancelling it.

**Trustworthy status (B3, B9)**

- **FR-011**: Every status change and edit MUST be decided on the booking's latest state, so
  simultaneous actions never move a booking out of a finished status.
- **FR-012**: The system MUST refuse to mark a booking attended or no-show before its date
  in hotel time.
- **FR-013**: The system MUST refuse an attendance time in the future or before the
  booking's date. A time given without a timezone MUST be read as hotel time.
- **FR-014**: Repeating a status change MUST remain harmless: the first time is kept and the
  booking is counted once.

**Booking value (B5, B6)**

- **FR-015**: Every activity MUST have a price basis, per person or per booking, that admins
  and permitted staff can set. Existing activities, and new ones where nobody
  chooses, MUST be per person.
- **FR-016**: A booking's value MUST be price × party size when priced per person, and the
  price alone when priced per booking, on every booking path and however it is paid,
  including activities included in a package.
- **FR-017**: A booking MUST keep the price and price basis it was made with. Later changes
  to the activity's price MUST NOT change existing bookings.
- **FR-018**: When the party size changes, the value MUST be recalculated from the booking's
  own price and price basis, unless staff entered the value by hand (FR-020).
- **FR-019**: When the activity changes, the booking MUST take the new activity's price,
  price basis, currency and value, unless staff give a value in the same edit.
- **FR-020**: Staff MUST be able to enter a value by hand when creating or editing a booking.
  It MUST be kept until they change it or the activity changes.
- **FR-021**: The price basis MUST appear wherever staff or the AIs see an activity's price.
- **FR-022**: The value reported for a recommendation MUST match its booking's current value.

**Reminders (B7)**

- **FR-023**: When a booking's date, time or activity changes, any unsent reminder MUST be
  replaced by one that suits the new schedule.
- **FR-024**: A guest MUST get at most one reminder per booking schedule, and MUST be able to
  get a new one after a reschedule. A booking moved back to an earlier schedule gets no second
  reminder if that schedule's reminder was already sent or skipped.

**The right guest (B8)**

- **FR-025**: The system MUST refuse to link a booking to a reservation or stay the booking's
  guest is not part of, when creating or editing. The primary guest and every named guest
  count as part of it.
- **FR-030**: When staff do not choose a reservation or stay, the system MUST save the booking
  unlinked and MUST NOT guess one. The Admin AI keeps linking the stay of a guest who is in
  the house now, as it does today.
- **FR-033**: The system MUST refuse to link a booking to a cancelled or no-show reservation.
  Imported bookings are exempt, because they record history.

**All fixes**

- **FR-026**: Every change to a booking made by these rules MUST be in the audit history,
  with who caused it and why.
- **FR-027**: These rules MUST only read and change data of the hotel concerned.
- **FR-028**: Every refusal MUST change nothing and give a reason the person or AI can act on.

### Key Entities

- **Activity**: gains a price basis (per person or per booking).
- **Activity booking**: keeps the price and price basis it was made with, and whether its
  value was calculated or entered by staff.
- **Reservation and stay**: their cancellation, no-show and early check-out now affect the
  activity bookings linked to them.
- **Booking reminder**: belongs to one booking schedule, not to the booking for good.
- **Recommendation outcome**: its value follows the booking credited to it.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Each of the ten bugs has a test that fails before the fix and passes after it.
- **SC-002**: No AI booking is saved without a stated party size or for an unidentified
  catalogue activity.
- **SC-003**: Once a reservation is cancelled, marked no-show or ended early, staff know in
  the same step what happened to every affected activity booking.
- **SC-004**: Every booking that is confirmed and cancelled at the same moment ends cancelled, in 100
  of 100 attempts from outdated copies and in a test with two real connections.
- **SC-005**: Booking value equals the expected amount for both price bases on every booking
  path, and after every party or activity change.
- **SC-006**: Every rescheduled booking gets exactly one reminder for its new schedule,
  whenever the existing reminder rules allow one. The exception is a booking moved back to a
  time whose reminder was already sent or skipped.
- **SC-007**: No booking can be linked to a reservation or stay its guest is not part of.
- **SC-008**: Bookings unaffected by these bugs behave as before.

## Assumptions

- Capacity stays per day and pending bookings keep holding places until staff act, as decided
  in spec 006.
- The desk screen keeps its default party of 1, because staff see the number before saving.
  Only the AI paths must state it.
- The no-show date rule (FR-012) is the same as the attendance rule, because both record what
  happened on the day.
- An activity's price covers all its days when it lasts more than one.
- Refunds for prepaid bookings are handled outside the system.
- Taxes, discounts, child prices and payments are not part of the booking value.
- Freed places and changed bookings do not trigger a new guest message. Guest messages about
  staff decisions belong to the later booking lifecycle work.
- There is no production data, so existing bookings need no correction.
- The frontend needs the price basis on the activity form, the value on the booking form and
  the affected bookings before and after a reservation change. It is updated separately.
- This feature depends on activity bookings (006), guest messaging (010), reservation guests
  (014) and the reservation lifecycle (015).
