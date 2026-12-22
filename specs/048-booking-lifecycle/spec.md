# Feature Specification: Booking Lifecycle

**Feature Branch**: `048-booking-lifecycle`

**Created**: 2026-12-22

**Status**: Draft

**Input**: User description: "Booking lifecycle: what happens to an activity booking after it is made. Follows spec 046 (booking bug fixes), which is on main."

## Overview

Today every activity booking a guest makes on WhatsApp waits for staff, but nobody tells staff
it is there. When staff then confirm, move or cancel it, the guest hears nothing, unless they
had asked for the cancellation themselves. Guests arrive for activities that were moved or
cancelled, and staff miss bookings that need an answer.

This feature lets each hotel choose between instant confirmation and staff approval, tells
staff about new bookings, tells guests what happened to their booking, and shows staff which
bookings are hit when an activity changes.

**Terms**:

- *Concierge booking*: a booking the guest makes in the WhatsApp chat with the AI concierge.
  A *desk booking* is made by staff, or by the Admin AI acting for them.
- *Catalogue booking* and *free-text booking*: for an activity in the hotel's catalogue, or
  for something that is not in it.
- *Waiting booking*: a concierge booking that staff have not yet approved or declined.
- *Declined*: staff cancel a booking that was still waiting. *Cancelled*: a confirmed booking,
  or a desk booking, is cancelled.
- *Moved*: the booking's date, time or activity changed.
- *Booking update*: the message telling a guest their booking was confirmed, declined, moved
  or cancelled, or that their request to cancel it was answered.
- *WhatsApp window*: the 24 hours after a guest's last message, the only time WhatsApp lets
  the hotel write to them freely.

## Clarifications

### Session 2026-12-22

- Q: How long does a booking wait for approval before it expires? → A: It never expires.
  Automatic expiry is removed completely, and no hotel can turn it on. This replaces the
  earlier decision that a waiting booking expires after a time the hotel sets.
- Q: What happens to a booking still waiting when its activity starts? → A: Nothing
  automatic. It stays in the list for staff and keeps holding its places.
- Q: When do staff get their one reminder about a waiting booking? → A: 6 hours after it was
  made, or halfway to the activity's start if that comes first.
- Q: Does a prepaid waiting booking expire? → A: No, like every other booking.
- Q: Is a guest who asked to stop unrequested messages still told about their own booking?
  → A: Yes. Offers and suggestions stay stopped.
- Q: What do the two channel switches control? → A: Booking updates only. Activity reminders,
  offers and notices about completed service requests keep their current rules.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - The hotel chooses how WhatsApp bookings are confirmed (Priority: P1)

An admin chooses whether concierge bookings are confirmed at once when places are free, or
wait for staff approval. Guests are told honestly which of the two happened.

**Why this priority**: It decides what a booking means to the guest. Everything else in this
feature follows from it.

**Independent Test**: Book a catalogue activity in chat under each setting. With instant
confirmation the booking is confirmed; with staff approval it waits, and the guest is told so.

**Acceptance Scenarios**:

1. **Given** a hotel that never changed the setting, **When** a guest books a catalogue
   activity with free places in chat, **Then** the booking is confirmed at once and the
   concierge's reply says so, with the reference.
2. **Given** staff approval is on, **When** a guest books in chat, **Then** the booking waits,
   holds its places, and the reply says staff will confirm it.
3. **Given** instant confirmation, **When** a guest makes a free-text booking, **Then** it
   waits for staff and the reply says so.
4. **Given** either setting, **When** no places are free, **Then** no booking is made, as today.
5. **Given** a waiting booking, **When** the admin switches the hotel to instant confirmation,
   **Then** that booking keeps waiting, and only new bookings are confirmed at once.
6. **Given** either setting, **When** staff make a desk booking, **Then** it behaves as today.

---

### User Story 2 - Guests know what happened to their booking (Priority: P1)

When staff confirm, decline, move or cancel a booking, the guest is told by WhatsApp and
email. When nobody could tell them, staff see it and can call.

**Why this priority**: A guest who was not told turns up for an activity that is not there.

**Independent Test**: Confirm, decline, move and cancel bookings of a guest with an open
WhatsApp window and an email address. Each change sends one message on each channel. Repeat
with the window closed and no email address, and check the booking shows "Guest not told".

**Acceptance Scenarios**:

1. **Given** both switches on, an open window and an email address, **When** staff confirm a
   waiting booking, **Then** the guest gets one WhatsApp message and one email.
2. **Given** both switches on and a closed window, **When** staff move a booking, **Then** the
   guest gets the email only, and the booking shows they were told by email.
3. **Given** only WhatsApp on and a closed window, **When** staff cancel a booking, **Then**
   no email is sent, even if there is an address, and the booking shows "Guest not told" with
   the reason.
4. **Given** both switches off, **When** staff confirm a booking, **Then** nothing is sent and
   the booking shows "Guest not told".
5. **Given** staff cancel a booking with an internal reason and a note for the guest, **Then**
   the message carries the note and never the reason.
6. **Given** staff change only the party size or the internal notes, **Then** nothing is sent.
7. **Given** a guest whose language is Arabic, **Then** the message is in Arabic.
8. **Given** a guest asked to cancel and staff approve, **Then** the guest gets one
   booking update about it, not two, following the switches.
9. **Given** a booking confirmed instantly in chat, **Then** no separate confirmation message
   is sent, because the concierge's reply is the confirmation.
10. **Given** a reservation ends and three of its bookings are cancelled with it, **Then** the
    guest gets one update listing all three, not three updates.
11. **Given** a guest who asked to stop unrequested messages, **When** staff move their
    booking, **Then** they are still told.
12. **Given** a booking confirmed instantly, **When** the concierge's reply could not be sent or
    was replaced by a fixed one, **Then** the guest gets a booking update, and the booking shows
    whether they were told.

---

### User Story 3 - Staff know a booking came in (Priority: P1)

Staff who handle bookings are told when the concierge takes one, and reminded once if it is
still waiting.

**Why this priority**: Staff approval only works if staff know there is something to approve.
With no automatic expiry, a missed booking would hold its places without an answer.

**Independent Test**: With staff approval on, book in chat and check that permitted staff get
a notice. Leave the booking for 6 hours and check that exactly one reminder arrives.

**Acceptance Scenarios**:

1. **Given** staff approval is on, **When** the concierge takes a booking, **Then** staff
   allowed to change booking statuses get a notice in the app and by email, saying it needs an
   answer.
2. **Given** a booking confirmed instantly, **Then** the same staff get a notice in the app;
   email is off unless they turned it on.
3. **Given** a booking waiting for 6 hours, with its activity far ahead, **Then** staff get
   one reminder, and no more after it.
4. **Given** a booking made 4 hours before the activity starts and still waiting, **Then** the
   reminder comes 2 hours after the booking.
5. **Given** staff approve or decline before the reminder is due, **Then** no reminder is sent.
6. **Given** the activity has started and the booking is still waiting, **Then** it stays in
   the list for staff and keeps its places.
7. **Given** staff of another hotel, or staff without the permission, **Then** they get neither
   the notice nor the reminder.

---

### User Story 4 - Staff see which bookings an activity change affects (Priority: P2)

When staff close an activity, deactivate it or cut its capacity, they see the bookings that no
longer fit, so they can move or cancel them.

**Why this priority**: These guests hold bookings that cannot take place, but the change is
made by staff, who can already look the bookings up by hand.

**Independent Test**: Give an activity bookings on two days, close it for one of them, and
check that only that day's bookings are listed and none has changed.

**Acceptance Scenarios**:

1. **Given** an activity with upcoming bookings, **When** staff deactivate it, **Then** they
   see all its upcoming live bookings.
2. **Given** staff close the activity for certain dates, **Then** they see the live bookings
   on those dates only.
3. **Given** a day with 8 places booked, **When** staff cut the daily capacity to 5, **Then**
   they see that day, by how many places it is over, and all its live bookings.
4. **Given** the new capacity still covers every day, **Then** nothing is listed.
5. **Given** any of these changes, **Then** it is saved, no booking changes, and no guest is
   told anything until staff act on a booking.
6. **Given** staff who may change activities but not view bookings, **Then** they see how many
   bookings are affected but no guest details.

---

### User Story 5 - Guests can give an email address in chat (Priority: P3)

When booking, the concierge may ask a guest with no email address on file for one, so updates
can reach them after the WhatsApp window closes.

**Why this priority**: It lets more guests be reached, but booking works without it.

**Independent Test**: Book as a guest with no address. The concierge asks once, the booking is
made whether or not the guest answers, and a valid address given is saved.

**Acceptance Scenarios**:

1. **Given** no address on file and email updates on, **When** the guest books, **Then** the
   concierge may ask for one, and says it is for updates about the booking.
2. **Given** the guest ignores or refuses the question, **Then** the booking stands and they
   are not asked again for the next 24 hours.
3. **Given** the guest gives an invalid address, **Then** it is not saved and the booking stands.
4. **Given** an address is on file or email updates are off, **Then** the concierge does not ask.

---

### User Story 6 - No "Book" button for guests who are not coming (Priority: P3)

Staff looking at the recommendations of a cancelled or no-show reservation no longer see a
"Book" button, because such a booking is always refused.

**Why this priority**: It removes a dead end, but nothing wrong can be saved today.

**Independent Test**: Open the recommendations of an active, a cancelled and a no-show
reservation, and check that only the active one offers "Book".

**Acceptance Scenarios**:

1. **Given** a cancelled or no-show reservation, **When** staff view its recommendations,
   **Then** there is no "Book" button.
2. **Given** the reservation becomes active again, **Then** the button is back.

### Edge Cases

- **Several quick changes**: a booking moved twice before the first message goes out produces
  one message with the final details.
- **Changed, then cancelled before the message goes out**: only the cancellation is sent.
- **Moved back before the message goes out**: nothing has changed for the guest, so nothing is
  sent.
- **One channel fails, the other works**: the guest counts as told, and the failure is visible.
- **All enabled channels fail**: the booking shows "Guest not told". The staff change stands.
- **Activity already over**: confirming, moving or cancelling a booking whose day has passed
  sends nothing and does not show "Guest not told".
- **Waiting free-text booking with no date**: the reminder comes after 6 hours.
- **Waiting booking moved by staff**: the guest is told of the new time and that it is still
  waiting. The reminder follows the new start if it has not been sent.
- **Places sold past capacity while a booking waits**: staff approval still works, because the
  booking has held its places from the start.
- **Reservation ends with bookings still waiting**: they are cancelled with it and appear in
  the one combined message.
- **Prepaid booking kept when the reservation ends**: it did not change, so it is not in the
  message.
- **Repeated request**: confirming or cancelling twice, or a retried chat message, never sends
  a second guest message or staff notice.
- **Switch changed while a message is waiting**: the switches at the time of sending decide.
- **Guest with no phone number or email**: "Guest not told", with the reason.
- **Suspended hotel**: no messages, reminders or notices go out, as today.
- **A message that is never picked up**: after 15 minutes the booking shows "Guest not told", and
  the message is not sent later.
- **Reply lost for a booking that waits for staff**: no extra message is sent. The guest is told
  when staff answer.

## Requirements *(mandatory)*

### Functional Requirements

**Confirmation mode**

- **FR-001**: Each hotel MUST have a setting for concierge bookings: confirm instantly, or
  staff approve each one. The default MUST be instant.
- **FR-002**: With instant confirmation, a concierge booking of a catalogue activity that
  passes the availability checks MUST be confirmed in the same step.
- **FR-003**: A free-text concierge booking MUST wait for staff under either setting.
- **FR-004**: The concierge MUST tell the guest whether the booking is confirmed or waiting for
  staff, and MUST NOT describe a waiting booking as confirmed.
- **FR-005**: Changing the setting MUST affect new bookings only.
- **FR-006**: The system MUST NOT expire, cancel or decline a waiting booking because of time.
  It MUST hold its places until someone acts on it or its reservation ends.
- **FR-007**: Staff MUST be able to list the bookings that are waiting for an answer.

**Telling the guest**

- **FR-008**: The system MUST send a booking update when a booking is confirmed, declined,
  moved or cancelled, whoever made the booking and whoever made the change, except where
  FR-009 to FR-012 say otherwise.
- **FR-009**: A booking confirmed instantly in chat MUST NOT cause a separate message, because
  the concierge's reply tells the guest. When that reply was not sent, or a fixed reply went out
  in its place, the guest MUST get a booking update instead.
- **FR-010**: A change of party size, notes, value or links alone MUST NOT cause a message, and
  neither MUST attendance, no-show or import.
- **FR-011**: When one reservation change cancels several bookings, the guest MUST get one
  combined update. When those bookings belong to different guests, each guest MUST be told only
  about their own.
- **FR-012**: A change to a booking whose last day has passed MUST NOT cause a message.
- **FR-013**: Each hotel MUST have two settings, one for WhatsApp and one for email, that turn
  booking updates on or off. Both MUST be on by default, and MUST control nothing else.
- **FR-014**: An update MUST go out on every channel that is switched on and can reach the
  guest. WhatsApp MUST be used only while its window is open.
- **FR-015**: A channel that is switched off MUST NOT be used as a fallback for the other.
- **FR-016**: When no channel reached the guest, the booking MUST show "Guest not told" and
  why. Otherwise it MUST show which channels were used and when. It describes the latest
  update only.
- **FR-017**: The answer to a guest's cancellation request MUST follow the same switches and be
  shown on the booking the same way. One cancellation MUST never produce two updates.
- **FR-018**: Each booking change MUST produce at most one message per channel, even when a
  request or a send is repeated.
- **FR-019**: Messages MUST be fixed text in the guest's language, Arabic or English (English
  when neither is known), and MUST NOT be written by the AI. They MUST name the hotel, the
  activity, its date and time, and the booking reference.
- **FR-020**: Staff and the Admin AI MUST be able to add an optional note for the guest when
  declining or cancelling. The internal reason MUST NOT be sent to the guest, and the screen
  MUST make clear which text the guest will read.
- **FR-021**: Booking updates MUST be sent to guests who asked to stop unrequested messages.
- **FR-022**: A failed or impossible message MUST NOT block or undo the booking change.

**Telling staff**

- **FR-023**: When the concierge takes a booking, the system MUST notify the hotel's staff who
  may change booking statuses, in the app and by email, through the existing staff notices and
  each person's own email preferences. The notice MUST say whether an answer is needed.
- **FR-024**: Email for this notice MUST be on by default when the booking waits for staff, and
  off by default when it was confirmed instantly.
- **FR-025**: The system MUST send one reminder to the same staff when a booking is still
  waiting 6 hours after it was made, or halfway to its start if that is sooner.
- **FR-026**: Staff notices about bookings MUST NOT be sent by WhatsApp.

**Affected bookings**

- **FR-027**: When staff deactivate, delete or close an activity, or cut its capacity, the
  system MUST show them which upcoming live bookings no longer fit. The Admin AI cannot make
  such a change today; if it ever can, the same rule applies to it.
- **FR-028**: For a capacity cut, the system MUST show each day that is over, by how many
  places, and all that day's live bookings. It MUST NOT pick which guests lose their place.
- **FR-029**: These warnings MUST NOT block the change, alter a booking or message a guest.
- **FR-030**: Booking and guest details in the warning MUST be shown only to people allowed to
  view bookings. Others MUST see only the number affected.

**Email address in chat**

- **FR-031**: The concierge MAY ask for an email address when a guest books, only if none is on
  file and email updates are on, and at most once in 24 hours.
- **FR-032**: Asking MUST NOT delay, block or change the booking.
- **FR-033**: A valid address the guest gives MUST be saved on that guest's own record. An
  address already on file MUST NOT be replaced this way.

**Recommendations screen**

- **FR-034**: The "Book" button MUST NOT appear on recommendations of a cancelled or no-show
  reservation.

**All of the above**

- **FR-035**: Every automatic confirmation, guest message result, saved address and setting
  change MUST be in the audit history, with who or what caused it.
- **FR-036**: Everything here MUST read and change only the data of the hotel concerned.
- **FR-037**: The settings MUST be readable and changeable only by people allowed to manage
  the hotel's settings of that kind.

### Key Entities

- **Hotel booking settings**: the confirmation mode and the two guest-message switches.
- **Activity booking**: gains whether it waits for staff, and what the guest was last told: the
  result, channels, time, and the reason if they were not told.
- **Booking update**: one message to one guest about one change to one or more bookings.
- **Staff booking notice**: tells staff about a new concierge booking, with one later reminder
  if it is still waiting.
- **Guest**: may gain an email address given in chat.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: With instant confirmation, a guest who books an available catalogue activity has
  a confirmed booking by the concierge's next reply, with no staff action.
- **SC-002**: At least 95% of booking updates are sent within 1 minute of the change.
- **SC-003**: After every confirmation, decline, move or cancellation that calls for an update,
  the booking shows either how the guest was told or "Guest not told". None is left unknown.
- **SC-004**: No guest gets two messages on the same channel about the same change, including
  when requests are repeated.
- **SC-005**: Permitted staff get a notice within 1 minute for every concierge booking, and
  exactly one reminder for every one that waits past its reminder time.
- **SC-006**: No booking changes status because of time alone.
- **SC-007**: Every live booking that no longer fits after an activity change is listed, and
  none that still fits.
- **SC-008**: No internal cancellation reason ever appears in a guest message.
- **SC-009**: No booking fails or is delayed because the guest gave no email address.

## Assumptions

These are suggested defaults that the owner has not confirmed one by one:

- Free-text bookings always need staff, because their places cannot be checked.
- Staff email about new bookings is on by default only when staff must act.
- Messages are fixed text, never written by the AI.
- The concierge's reply counts as telling the guest about an instantly confirmed booking.
- A change of party size alone sends no message.
- The internal cancellation reason and the note to the guest are separate texts.
- The combined message covers every way a reservation ends: cancelled, no-show, early
  check-out and deleted. No-show guests are included, because some are only arriving late.
- Deleting an activity, or removing opening days or hours, counts as closing it.
- An email address given in chat is saved as typed once it looks valid, without a verification
  message. It never identifies the guest until staff enter a different address: staff who find it
  correct cannot mark it as checked. The guest is still recognised by phone number.
- Automatic reservation vouchers are not sent to an address given in chat, because a mistyped one
  would send a stranger the guest's details (owner, 2026-12-22). Staff can still send one by hand.
- The 6-hour reminder time is the same for every hotel and is not a setting.

Dependencies and context:

- Constitution v3.1.0 (2026-12-22) lets booking updates use WhatsApp and email together, or
  email alone. Before it, email could reach a guest only when WhatsApp rules forbade the message.
- With no expiry, a booking nobody answers holds its places until staff act or its reservation
  ends. The owner accepted this; the notice, reminder and waiting list are the safeguards.
- Pending bookings hold places and capacity is counted per day, as decided in spec 006.
- This feature builds on activity bookings (006), guest messaging (007, 010), staff notices
  (037), hotel settings (039) and booking fixes (046).
- Story 6 and the screens for the other stories are built in the separate frontend.

## Out of Scope

- Automatic expiry of waiting bookings.
- Time slots, waitlists, booking cutoffs and cancellation deadlines.
- WhatsApp messages to staff, and WhatsApp template messages.
- Guests changing or cancelling a booking themselves. They still ask staff.
- Activity reminders, offers and service request notices, which keep their current rules.
