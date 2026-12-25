# Feature Specification: Reservation Payments

**Feature Branch**: `051-reservation-payments`

**Created**: 2026-12-25

**Status**: Draft

**Input**: User description: "Record what guests pay for reservations as sales. Not when a reservation is confirmed, but with Mark as paid, in parts: a deposit now and the rest later, under a new Rooms category."

## Context

Sales (spec 049) record money the hotel received: added by hand, from an activity booking, or
imported. Room income, usually the largest part, is missing. An activity booking is paid once and in
full. Rooms are often paid in parts, so a reservation needs several payments and a balance.

A **confirmed reservation is not a payment**: many guests pay on arrival, some cancel and some never
come. Only money staff say they received is recorded.

## Clarifications

### Session 2026-12-25

- Q: Should confirming a reservation record a sale? → A: No. Staff use Mark as paid.
- Q: Can a reservation be paid in parts? → A: Yes.
- Q: Show expected income from confirmed reservations? → A: Not in this feature.
- Q: Can a Rooms sale be added by hand or by import? → A: No, only from a reservation.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Record a payment on a reservation (Priority: P1)

Sara's reservation is worth 600 USD. She sends a 200 USD deposit. Staff open the reservation, click
Mark as paid, change the pre-filled 600 to 200 and confirm. The reservation shows "Paid 200 of 600
USD". On arrival she pays the rest: 400 is pre-filled, staff confirm, and it shows "Paid".

**Why this priority**: This is the whole feature in its smallest useful form.

**Independent Test**: Record two payments on one reservation and check the balance after each, and
both sales under Rooms.

**Acceptance Scenarios**:

1. **Given** a reservation worth 600 USD with no payments, **When** staff click Mark as paid,
   **Then** 600 is pre-filled in USD and only the amount and time can be changed.
2. **Given** they confirm 200, **When** the reservation is shown again, **Then** it says "Paid 200 of
   600 USD", and one sale of 200 USD in Rooms exists for its primary guest.
3. **Given** 400 is left, **When** staff click Mark as paid again, **Then** 400 is pre-filled, and
   after confirming it says "Paid" and the button is gone.
4. **Given** 400 is left, **When** staff enter 500, **Then** it is refused and names the 400 left.
5. **Given** two people each record the last 400 at the same moment, **When** both confirm, **Then**
   only one is saved and the other is told nothing is left to pay.
6. **Given** a cancelled reservation, **When** staff open it, **Then** Mark as paid is not offered,
   and a direct attempt is refused.

---

### User Story 2 - See and correct what was paid (Priority: P1)

Staff open a reservation and see each payment: amount, time and who recorded it. One was entered
twice, so someone who may void sales voids it with a reason. The balance goes back up.

**Why this priority**: With several payments, a wrong one must be findable and correctable from the
start.

**Independent Test**: Record two payments, void one, and check the balance, the payment list and the
Sales totals.

**Acceptance Scenarios**:

1. **Given** a reservation with payments, **When** staff who may view sales open it, **Then** every
   payment is listed, voided ones crossed out with their reason.
2. **Given** "Paid 600 of 600", **When** the 400 payment is voided, **Then** it says "Paid 200 of 600
   USD" and 400 can be recorded again.
3. **Given** staff who may see reservations but not sales, **When** they open it, **Then** they see
   the balance but not the individual payments.

---

### User Story 3 - See room income in Sales (Priority: P2)

The admin opens Sales for this month and sees Rooms next to Activities, Food & drinks and Other. They
click Rooms, then a sale, and see which reservation it paid.

**Why this priority**: It completes the hotel's totals, but needs payments to exist first.

**Independent Test**: Record payments on two reservations and compare the Rooms total with a hand
calculation.

**Acceptance Scenarios**:

1. **Given** payments of 200 and 400 this month, **When** the admin opens Sales, **Then** Rooms shows
   600 USD.
2. **Given** a deposit in March for a stay in May, **When** the admin chooses March, **Then** the
   deposit is included; May includes only what was paid in May.
3. **Given** a Rooms sale, **When** it is opened, **Then** it shows the reservation's code and guest.

---

### Edge Cases

- **The reservation has no value, or 0**: nothing is pre-filled and there is no limit. It shows "Paid
  200 USD" with no "of", is never "Paid" in full, and more payments can be recorded.
- **Its value changes after a payment**: the balance follows. If less than what was paid, it shows
  "Paid 600 of 500 USD", and no further payment is accepted.
- **The guest pays more than agreed** (an extra night, a late check-out): staff raise the
  reservation's value first, then record the payment.
- **It is cancelled after a deposit**: the payments stay, because the hotel has the money. If it was
  given back, staff void them.
- **The guest never came**: a payment can still be recorded, for a no-show fee.
- **It is still pending**: a payment can be recorded, because a deposit often secures it. Paying does
  not confirm it.
- **It is deleted**: its payments stay in Sales with the guest and reservation code.
- **Several rooms on one reservation**: payments belong to the reservation, not to a room.
- **An activity booking on the same reservation**: it is paid on its own and never changes the
  reservation's balance.
- **Sales are switched off**: no button, balance or Rooms category appears.
- **A read-only account**: sees balances but cannot record payments.

## Requirements *(mandatory)*

### Functional Requirements

**Recording**

- **FR-001**: Staff MUST be able to record any number of payments on a reservation, each with an
  amount and a time.
- **FR-002**: Each payment MUST be one sale in the Rooms category, linked to the reservation and its
  primary guest, in the reservation's currency. The rules for a sale's amount, time and author are
  those of spec 049.
- **FR-003**: The amount MUST be pre-filled with what is left to pay, and MUST NOT exceed it, also
  when two people pay at the same moment. A reservation without a value has no limit.
- **FR-004**: A payment MUST be accepted for every status except cancelled.
- **FR-005**: Recording or voiding a payment MUST NOT change the reservation, and no change to a
  reservation MUST record or void a payment.
- **FR-006**: A reservation's currency MUST NOT change while it has a payment that is not voided.

**Showing**

- **FR-007**: A reservation MUST show what was paid (payments that are not voided) and what is left,
  and one of: Not paid, Partly paid, Paid. It is Paid when its value is above 0 and covered.
- **FR-008**: The reservation list MUST show the same label.
- **FR-009**: A reservation MUST list its payments, voided ones included, to staff who may view sales.
- **FR-010**: A sale's details MUST show the reservation it paid.

**The Rooms category**

- **FR-011**: Rooms MUST be a fourth sale category, in the list, the filter and the totals.
- **FR-012**: A Rooms sale MUST only come from a reservation. Adding one by hand or by import MUST be
  refused with a message that says to use the reservation, so no room payment is counted twice.

**Access and control**

- **FR-013**: Recording a payment requires the permission to add sales and to see the reservation;
  voiding requires the permission to void sales. There is no new permission.
- **FR-014**: Anyone who can see a reservation MUST see its balance; the individual payments require
  the permission to view sales.
- **FR-015**: One hotel's reservations and payments MUST never be visible to or changed by another.
- **FR-016**: Every payment and void MUST appear in the activity log with who did it.
- **FR-017**: Everything here MUST stay behind the sales switch, off by default. While it is off,
  reservations work exactly as today.
- **FR-018**: The AI concierge and the admin advisor MUST NOT read or record payments, and guest
  vouchers MUST NOT show them.

### Key Entities

- **Sale** (existing): gains an optional reservation. A sale pays for a booking or a reservation,
  never both.
- **Reservation** (existing): gains a balance, always worked out from its value and its payments and
  never stored.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Staff can record a payment from an open reservation in under 15 seconds.
- **SC-002**: The balance equals a hand calculation for every tested mix of payments, voids and value
  changes.
- **SC-003**: No reservation with a value is ever recorded as paid beyond what was left at that
  moment, also with two people paying at once.
- **SC-004**: The Rooms total equals the sum of the payments received in the chosen dates, in each
  currency.
- **SC-005**: With sales switched off, every existing reservation journey behaves as it does today.

## Assumptions

- The reservation's value is the full price of the stay. It is typed or imported, not calculated.
- A payment is recorded for the primary guest, whoever actually paid.
- Money from a booking site is recorded when the hotel receives it. If the site keeps a commission,
  staff record what arrived and set the reservation's value to match.
- Existing reservations start as Not paid. There is no production data to convert.
- Out of scope: payment method, invoices, guest bills, room charges, automatic refunds, payment
  reminders, importing room payments, expected income, filtering reservations by payment, and adding
  up a reservation together with its activity bookings.
- **Governance**: as with spec 049, this only records money. Switching sales on for hotels still needs
  the owner's approval and the constitution and roadmap update.
