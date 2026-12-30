# Feature Specification: Simple Sales

**Feature Branch**: `049-simple-sales`

**Created**: 2026-12-25

**Status**: Draft

**Input**: User description: "The transactions module is overengineered and too complex. Redesign it but keep its main purpose: what did guests buy, and how much did the hotel earn? Write the spec from these journeys: (1) a guest pays for a booked activity and staff mark the booking as paid; (2) a guest buys something without a booking and staff add a sale; (3) a hotel with its own POS imports its sales from a fixed template; (4) staff void a mistake with a reason; (5) the admin checks totals by date and category."

## Context

The platform has a transactions ledger that is switched off for every hotel. Sales can only
enter it through a spreadsheet import with column matching, mistakes are corrected with
opposite entries, every row carries an evidence level, and it shows no totals. It also has
four known faults: amounts such as "1,200.50" are misread, sale times ignore the hotel's time
zone, a reversed payment still counts as paid, and the same file can be imported twice.

This feature **replaces** that ledger with a simple list of sales. The old ledger, its screens
and its permissions are deliberately retired. A sale is a **record** that money was received;
the platform never collects the money itself.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Add a sale and see it in the list (Priority: P1)

A guest buys something without a booking, for example a walk-in massage for 40 USD. Staff open
Sales, click Add sale, enter the item, category and amount, optionally choose the guest who is
staying, and save.

**Why this priority**: This is the smallest version that answers "what did guests buy?". Every
other story builds on it.

**Independent Test**: Add one sale with a guest and one without, and confirm both appear in the
sales list with the right details.

**Acceptance Scenarios**:

1. **Given** staff who may add sales, **When** they save an item, category and amount, **Then**
   the sale appears in the list with the current hotel time, the hotel's currency and their name.
2. **Given** a guest who is staying in room 204, **When** staff search by "204" or the guest's
   name and choose them, **Then** the sale shows that guest and room.
3. **Given** no guest is chosen, **When** the sale is saved, **Then** it shows "No guest".
4. **Given** an amount that is zero, negative or not a number, or a time in the future, **When**
   staff save, **Then** nothing is saved and the field with the problem is named.
5. **Given** staff of another hotel, **When** they open Sales, **Then** they never see this sale.

---

### User Story 2 - Mark a booking as paid (Priority: P1)

Sara booked a diving trip for 60 USD and pays at the desk. Staff open her booking, click Mark as
paid, check the pre-filled amount and confirm. The booking shows Paid and the sale appears in
the sales list.

**Why this priority**: It connects bookings to the money received, with almost no typing.

**Independent Test**: Mark a payable booking as paid, then confirm that the booking shows Paid
and that one linked sale exists.

**Acceptance Scenarios**:

1. **Given** a confirmed booking worth 60 USD, **When** staff click Mark as paid, **Then** the
   item, guest, amount and currency are already filled in and only the amount and time can be
   changed.
2. **Given** staff confirm, **When** the booking is shown again, **Then** it says Paid and links
   to its sale.
3. **Given** a booking included in the guest's package, **When** staff open it, **Then** Mark as
   paid is not offered, and a direct attempt is refused.
4. **Given** a booking that is already paid, **When** someone tries to mark it as paid again,
   even at the same moment, **Then** only one sale exists and the second attempt is refused.
5. **Given** a pending or cancelled booking, **When** staff open it, **Then** Mark as paid is not
   offered, and a direct attempt is refused.

---

### User Story 3 - See what the hotel earned (Priority: P1)

The admin opens Sales, chooses dates, and sees total sales and totals by category, for example
Food & drinks 2,400 USD and Activities 5,100 USD. They click a category to see its
sales, then a sale to see its guest, booking and who added it.

**Why this priority**: This is the second half of the main purpose, and the old module never
offered it.

**Independent Test**: Add sales in several categories, dates and currencies, and compare the
totals with a hand calculation.

**Acceptance Scenarios**:

1. **Given** sales this month, **When** the admin opens Sales, **Then** the page shows this
   month's total, the totals by category, and the matching sales below.
2. **Given** sales in USD and EUR, **When** totals are shown, **Then** each currency has its own
   total and they are never added together.
3. **Given** the admin clicks a category, **When** the list reloads, **Then** it shows only that
   category's sales for the same dates.
4. **Given** a sale made at 00:30 hotel time on 1 March, **When** the admin chooses March,
   **Then** the sale is included, and it is not included in February.
5. **Given** no sales in the chosen dates, **When** the page opens, **Then** it says so plainly.

---

### User Story 4 - Void a mistake (Priority: P2)

Someone entered the wrong amount. Staff who may void sales open the sale, click Void and write
a reason. The sale stays visible but crossed out, leaves the totals, and no longer counts as a
payment. They then add the correct sale.

**Why this priority**: Mistakes are certain, but recording and viewing sales come first.

**Independent Test**: Void a sale linked to a booking and confirm that the totals, the booking
and the sale's details all change.

**Acceptance Scenarios**:

1. **Given** a sale, **When** staff void it with a reason, **Then** it is shown crossed out with
   the reason, who voided it and when, and it leaves every total.
2. **Given** a voided sale that paid for a booking, **When** the booking is opened, **Then** it
   no longer says Paid and can be marked as paid again.
3. **Given** no reason is written, **When** staff try to void, **Then** it is refused.
4. **Given** a sale that is already voided, **When** someone voids it again, **Then** it is
   refused and the first reason is kept.
5. **Given** any user, **When** they look for a way to edit, delete or un-void a sale, **Then**
   there is none.

---

### User Story 5 - Import sales from a POS (Priority: P2)

A hotel's restaurant makes 200 sales a day in its own POS. At the end of the day staff copy the
export into the platform's template, click Import and upload it. They either see which rows to
fix, with nothing saved, or how many sales were added and matched to guests.

**Why this priority**: It is essential for hotels with a POS, but hotels without one can use the
feature fully without it.

**Independent Test**: Upload a correct file, the same file again, and a file with errors, and
compare the results with the sales list.

**Acceptance Scenarios**:

1. **Given** a correct file of 200 rows, 185 of them for rooms with a guest at the time of sale,
   **When** it is uploaded, **Then** the result says "200 sales added, 185 matched to guests".
2. **Given** a file where row 14's amount is not a number, **When** it is uploaded, **Then**
   nothing is saved and the result says what is wrong with row 14, along with every other
   wrong row.
3. **Given** the same file is uploaded twice, **When** the second upload finishes, **Then** no
   sale is added and all rows are reported as already imported.
4. **Given** a row for a room that was empty at the time of sale, **When** it is imported,
   **Then** the sale is added as "No guest" and is never given to the previous or next guest.
5. **Given** a row with a booking code, **When** it is imported, **Then** that booking becomes
   Paid under the same rules as Mark as paid.
6. **Given** an amount written as "1,200.50", **When** it is imported, **Then** it is saved as
   1,200.50 or reported as an error, never as another number.

---

### Edge Cases

- **A paid booking is cancelled later**: the sale stays, because the money was received. The
  booking screen shows that it was paid. If the money was given back, staff void the sale.
- **Guest pays a different amount**: staff change the amount in Mark as paid; the booking's own
  expected value does not change.
- **Booking has no known price**: the amount is empty and must be entered.
- **Two guests change over in a room on the same day**: the time of sale decides. If more than
  one stay fits, the sale is saved as "No guest".
- **A guest moved to another room**: a sale charged to the old room before the move belongs to that
  guest, and one charged to it after the move does not.
- **Staff choose a guest who was not staying at the time of sale**: it is refused. The sale can be
  saved without a guest.
- **An imported row has a date but no time**: it is an error, because the guest could not be matched
  reliably.
- **The same receipt number appears twice in one file**: both rows are reported as errors, unless
  that receipt was already imported, in which case they are skipped.
- **A voided imported sale is in a later file**: its receipt number still counts as imported, so
  the mistake does not come back.
- **A booking was marked as paid at the desk and is also in the POS file**: with its booking code,
  the row is reported as already paid. Without the code the platform cannot know, and the
  template's instructions warn about this.
- **An empty file, a wrong template or too many rows**: the upload is refused with the reason.
- **The feature is switched off**: no sales screen, button, total or Paid label appears, and
  bookings work exactly as before.
- **A read-only account** (unpaid subscription): can view sales but cannot add, import or void.

## Requirements *(mandatory)*

### Functional Requirements

**Recording a sale**

- **FR-001**: Staff MUST be able to add a sale with an item, category, amount, currency and time,
  and optionally a stay.
- **FR-002**: The time MUST default to now and the currency to the hotel's currency. The time is
  always entered and shown in the hotel's time zone and MUST NOT be in the future.
- **FR-003**: The amount MUST be the amount received, greater than zero, with at most two decimal
  places. There is no separate quantity, unit price or discount.
- **FR-004**: The category MUST be one of a fixed list: Activities (anything the hotel
  offers as an activity: spa, trips, transfers), Food & drinks (everyday restaurant, bar and room
  service), Other. *Changed 2026-12-25*: nine categories split spa and transfer income between
  booked and walk-in sales.
- **FR-005**: Every sale MUST record how it was added (by hand, from a booking or by import), by
  whom and when.

**Paying for a booking**

- **FR-006**: Staff MUST be able to mark a booking as paid when it is confirmed, attended or a
  no-show, is not included in a package, and is not already paid.
- **FR-007**: Marking as paid MUST create one sale linked to the booking and its guest, in the
  Activities category and the booking's currency, with the amount pre-filled from the booking's
  expected value.
- **FR-008**: A booking MUST have at most one sale that is not voided, and is Paid exactly when it
  has one.
- **FR-009**: Paying or voiding MUST NOT change the booking's status, and a booking's status MUST
  NOT create or void a sale.

**Voiding**

- **FR-010**: Staff MUST be able to void a sale once, with a required reason. The reason, person
  and time MUST be kept and shown.
- **FR-011**: A voided sale MUST stay visible in the list, clearly marked, and MUST NOT count in
  any total, paid label or analytics figure.
- **FR-012**: Sales MUST NOT be editable, deletable or restorable by anyone.

**Importing**

- **FR-013** *(superseded by spec 055, 2026-12-30: any spreadsheet can be matched; the template stays)*: Staff MUST be able to download one fixed template and upload it filled in. It has
  receipt number, item, category, amount and time (required), and currency, room number and
  booking code (optional).
- **FR-014**: An import MUST be all or nothing: if any row is wrong, no sale is saved and every
  wrong row is listed with its row number and reason.
- **FR-015**: A row whose receipt number was already imported for the hotel MUST be skipped and
  counted, not treated as an error.
- **FR-016**: A row with a room number MUST be matched to the stay that was in that room at the
  time of sale, and to no guest if there is none or more than one. An unknown room number is an
  error.
- **FR-017**: A row with a booking code MUST follow FR-006 to FR-008 and use that booking's guest.
  A code that is unknown or belongs to a booking that cannot be paid is an error.
- **FR-018**: The result MUST show how many sales were added, matched to guests, and skipped as
  already imported.
- **FR-019**: One file MUST accept at least 5,000 rows, and a larger one MUST be refused with the
  limit named.

**Viewing**

- **FR-020**: The Sales page MUST show, for the chosen dates (this month by default), the total and
  the totals by category, separately for each currency, above the list of sales.
- **FR-021**: The list MUST show time, item, category, guest, room and amount, be filterable by
  date, category and guest or "No guest", and be searchable by item, receipt number and guest.
  Every filter and search except voided status MUST apply to the totals too.
- **FR-022**: A sale's details MUST show its guest, room, booking, receipt number, how and by whom
  it was added, and any void.
- **FR-023**: Conversion analytics MUST keep the share of payable bookings that were paid and the
  value received, counting only sales that are not voided.

**Access and control**

- **FR-024**: There MUST be three permissions: view sales, add sales (by hand, from a booking and
  by import) and void sales. Admins hold all three; an employee without a staff role holds none.
- **FR-025**: Anyone who can see a booking MUST see whether it is paid; the sale itself requires
  the view permission.
- **FR-026**: A hotel's sales MUST never be visible to, linked to or changed by another hotel.
- **FR-027**: Adding, importing and voiding MUST appear in the activity history with who did it.
  An import is recorded as one entry with its counts.
- **FR-028**: The feature MUST stay behind the existing platform-wide switch, off by default. While
  it is off, nothing in this spec is visible or usable and no other feature changes.
- **FR-029** *(column matching returned for sales imports with spec 055)*: The old ledger's evidence levels, reversals, column matching, unit price, quantity,
  discount, department, seller reference, business date and stored original rows MUST be removed,
  together with its screens and permissions.

### Key Entities

- **Sale**: one amount received by a hotel. Has an item, category, amount, currency, time, how and
  by whom it was added, and optionally a stay, a booking and a receipt number. It is either active
  or voided; a voided sale has a reason, person and time.
- **Booking** (existing): a guest's place on an activity. Gains a Paid label, worked out from its
  active sale.
- **Stay** (existing): links a sale to a guest and room.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Staff can add a sale in under 30 seconds and mark a booking as paid in under 10.
- **SC-002**: Totals match a hand calculation exactly for every tested mix of dates, categories,
  currencies and voided sales.
- **SC-003**: Uploading the same file any number of times never changes the totals after the first.
- **SC-004**: No sale is ever given to a guest who was not in the room at the time of sale.
- **SC-005**: Every wrong row in a rejected file is reported in one upload, so a file can be
  corrected in a single pass.
- **SC-006**: A file of 5,000 rows finishes in under one minute.
- **SC-007**: An admin can find this month's earnings for one category within two clicks of opening
  the Sales page.
- **SC-008**: With the feature switched off, every existing booking, stay and analytics journey
  behaves as it does today.

## Assumptions

- There is no production data, so existing ledger rows are not converted.
- The category list is the same for all hotels. Hotels cannot add their own in this version.
- A booking is paid in full with one sale. Deposits and part payments are out of scope.
- "Prepaid" bookings are not Paid automatically; staff mark them, because only the hotel knows
  whether the money arrived.
- Payment method (cash, card, room charge) is not recorded.
- The AI concierge and admin advisor do not read or create sales, as today.
- Out of scope: guest bills, card payments, refunds, taxes, invoices, currency conversion, direct
  POS connections, and exporting sales.
- **Governance**: the constitution keeps guest payments and settlement outside the MVP and says no
  MVP feature may depend on the ledger. This feature only records sales and stays optional behind
  its switch. Switching it on for hotels goes beyond decision D11, so it needs the owner's approval
  and an update to the constitution and roadmap wording.
- The backend and the frontend are delivered together, and the feature stays off until the owner
  has tried it.
