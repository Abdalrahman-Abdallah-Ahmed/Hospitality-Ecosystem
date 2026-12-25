# Feature Specification: Hotel Currencies

**Feature Branch**: `052-hotel-currencies`

**Created**: 2026-12-25

**Status**: Draft

**Input**: User description: "Currency can be typed in too many places, which confuses users, and the dashboard adds different currencies together. One hotel currency plus a short list of other accepted currencies, set once. A guest may pay a reservation in another currency. No conversion."

## Context

A currency can be typed on the account, hotel, activity, booking, reservation and sale forms and in
the sales import. Staff do not know which one counts, and a typing mistake creates a currency the
hotel does not use. The dashboard's "booking value today" and "room revenue today" add amounts in
different currencies into one number and show it as US dollars.

Reservations really do arrive in different currencies, so one currency for everything is not enough.
This builds on sales (spec 049) and reservation payments (spec 051).

## Clarifications

### Session 2026-12-25

- Q: How should currencies be chosen? → A: One hotel currency plus a short list of other accepted
  currencies, set once in Settings. No exchange rates and no conversion.
- Q: Can a guest pay a reservation in a currency different from its price? → A: Yes. Staff enter what
  was received and how much of the reservation it covers.
- Q: Can an activity booking be paid in another currency? → A: No, only in the booking's currency.
- Q: What about existing records in other currencies? → A: There is only test data. The database can
  start fresh, so nothing is converted or carried over.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Set the hotel's currencies once (Priority: P1)

An admin of a hotel in Egypt sets the hotel currency to EGP and adds USD and EUR as accepted. From
then on, staff never type a currency code. Where a choice is possible they pick from those three, and
EGP is already chosen.

**Why this priority**: Every other story depends on the list, and it removes the confusion by itself.

**Independent Test**: Set the currencies, then create an activity, a booking, a reservation and a
sale, and check which currency each got and where a choice was offered.

**Acceptance Scenarios**:

1. **Given** a hotel with currency EGP and no other accepted currency, **When** staff open any form,
   **Then** no currency choice is shown and everything is saved in EGP.
2. **Given** USD is also accepted, **When** staff create a reservation or add a sale, **Then** they
   can choose EGP or USD, with EGP pre-selected.
3. **Given** the same hotel, **When** staff create or price an activity or a booking, **Then** there
   is no choice: it is EGP.
4. **Given** GBP is not accepted, **When** a reservation or sale arrives in GBP from a form, an
   import or the admin assistant, **Then** it is refused and the message says to add GBP in Settings.
5. **Given** USD was removed from the list, **When** an older USD reservation is opened, **Then** it
   still shows USD and can still be paid and edited.

---

### User Story 2 - Pay a reservation in another currency (Priority: P2)

A reservation is priced at 600 USD. The guest pays 15,000 EGP at the desk. Staff click Mark as paid,
choose EGP, enter 15,000 received and 300 USD covered. The reservation shows "Paid 300 of 600 USD",
and Sales shows 15,000 EGP under Rooms.

**Why this priority**: It is common at the desk and cannot be recorded today without converting by
hand and losing what was really received.

**Independent Test**: Record a payment in another currency and check the balance, the sale and the
Sales totals.

**Acceptance Scenarios**:

1. **Given** a 600 USD reservation, **When** staff record 15,000 EGP covering 300 USD, **Then** 300
   USD is left, one sale of 15,000 EGP exists, and the payment shows both amounts.
2. **Given** the received currency is the reservation's, **When** staff pay, **Then** only one amount
   is asked for, as today.
3. **Given** 300 USD is left, **When** they enter a covered amount of 400, **Then** it is refused and
   names the 300 left.
4. **Given** another currency is chosen, **When** the covered amount is left empty, **Then** nothing
   is saved: it is never guessed.
5. **Given** that payment is voided, **When** the reservation is shown, **Then** 600 USD is left and
   the 15,000 EGP leaves the totals.

---

### User Story 3 - Totals that never mix currencies (Priority: P1)

The manager opens the dashboard and sees today's booking value and room revenue as one figure per
currency, for example "5,000 EGP" and "100 USD".

**Why this priority**: Today's figures are wrong whenever two currencies exist.

**Independent Test**: Create reservations in two currencies and compare the dashboard with a hand
calculation.

**Acceptance Scenarios**:

1. **Given** today's reservations are 100 USD and 5,000 EGP, **When** the dashboard is opened,
   **Then** it shows 5,000 EGP and 100 USD separately, never 5,100.
2. **Given** only one currency has amounts, **When** it is opened, **Then** one figure is shown, in
   that currency, not in US dollars.
3. **Given** nothing today, **When** it is opened, **Then** it shows zero in the hotel currency.

---

### Edge Cases

- **The hotel currency is changed**: only new entries use it. Saved reservations, bookings, sales and
  activity prices keep their currency. An activity keeps showing its old currency until staff price
  it again.
- **The new hotel currency was on the accepted list**: it becomes the hotel currency and is not
  listed twice.
- **A reservation without a value** paid in another currency: the covered amount is still required,
  and there is no limit.
- **A reservation's currency** still cannot change while it has a payment that is not voided, also
  when the money was received in another currency.
- **A booking** is paid only in its own currency.
- **An import row with no currency** uses the hotel currency, or the booking's when it names one.
- **A new hotel** starts with the account's default currency and no other accepted currency.
- **Sales switched off**: the currency list and the dashboard fix still apply; payments stay hidden.
- **Platform billing** (plans, credits, the hotel's subscription) is not affected.

## Requirements *(mandatory)*

### Functional Requirements

**The hotel's currencies**

- **FR-001**: Each hotel MUST have one hotel currency and a list, possibly empty, of other accepted
  currencies, changed only by those who may change the hotel's general settings.
- **FR-002**: Only real three-letter currency codes MUST be accepted, chosen from a list and never
  typed freely.
- **FR-003**: Activities and bookings MUST use the hotel currency, with no choice. A booking of an
  activity uses the activity's currency.
- **FR-004**: New reservations and sales MUST default to the hotel currency and MUST only accept the
  hotel's currencies, from every entry point: forms, imports and the admin assistant.
- **FR-005**: A choice MUST be offered only when the hotel accepts more than one currency.
- **FR-006**: A record MUST keep the currency it was saved with. Changing the settings MUST NOT change
  or block existing records.
- **FR-007**: The account's default currency MUST only pre-fill new hotels.
- **FR-008**: A change to the hotel's currencies MUST appear in the activity log.

**Paying a reservation in another currency**

- **FR-009**: A reservation payment MAY be received in any of the hotel's currencies.
- **FR-010**: When it differs from the reservation's currency, staff MUST enter both the amount
  received and the amount of the reservation it covers. Neither is calculated.
- **FR-011**: The balance MUST use the covered amounts, and MUST NOT be exceeded, as in spec 051.
- **FR-012**: The sale, the Sales totals and the payment history MUST use the amount received. A
  payment in another currency MUST show both.
- **FR-013**: Activity bookings MUST be paid only in their own currency.

**Totals**

- **FR-014**: No total anywhere MUST add amounts in different currencies.
- **FR-015**: The dashboard's booking value and room revenue MUST be shown per currency, each labelled
  with its own.

### Key Entities

- **Hotel currencies**: the hotel currency and the other accepted ones.
- **Sale** (existing): a reservation payment also records how much of the reservation it covers.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: A hotel with one currency meets no currency field on any daily form.
- **SC-002**: Nobody can newly choose a currency the hotel has not set; only a record's own earlier currency is carried on.
- **SC-003**: Every total shown equals a hand calculation per currency, for any mix of currencies.
- **SC-004**: A payment in another currency is recorded in under 30 seconds, and both the amount
  received and the reservation's balance are exact.

## Assumptions

- Staff decide how much of a reservation a payment covers. The platform keeps no exchange rate and
  does not check that the two amounts make sense together.
- There is no production data. The database can start fresh, so no records are converted and
  migrations need no carry-over.
- Reservations from booking sites in a currency the hotel has not accepted are refused until an admin
  adds it.
- Out of scope: exchange rates, one combined total, currency of platform billing, and formatting by
  country.
- **Depends on** spec 051, on branch `051-reservation-payments` and not yet merged.
