# Feature Specification: Flexible Imports for Rooms, Activities and Sales

**Feature Branch**: `055-flexible-imports`

**Created**: 2026-12-30

**Status**: Draft

**Input**: User description: "for now only the reservations and sales has import feature, need to add that import feature also for rooms and activities"

## Context

Hotels can import reservations and sales today, in two different ways:

- **Reservations** accept any spreadsheet. The user matches the file's columns to the system's
  fields, and the hotel's choices are remembered (spec 016).
- **Sales** accept only the platform's own template (spec 049).

Rooms and activities have no import, so a hotel types them in one by one.

This feature gives rooms, activities and sales the way of working that reservations already
have: upload any spreadsheet, match its columns, check the result, import. It changes one
decision of spec 049: sales no longer need the fixed template (its FR-013), and column matching,
which its FR-029 removed, returns for sales. Every other sales rule stays.

## Clarifications

### Session 2026-12-30

- Q: Which import style should rooms and activities use? → A: Imports across the whole system must
  be flexible: accept any Excel sheet, then match its columns to the data the system needs. Sales
  must work this way too.
- Q: What happens when a file names a room type or activity category the hotel does not have? →
  A: The row is reported as an error and nothing is imported.
- Q: What happens when a room number or activity name already exists in the hotel? → A: The
  existing record is updated from the file.
- Q: Can names inside cells be matched when they differ from the platform's (`Restaurant` for Food &
  drinks, `DBL` for Double Room)? → A: Yes, for sale categories, room types and activity
  categories. The hotel's choices are remembered.
- Q: Which sheet of a file with several sheets is read? → A: The user picks it, starting from the
  first sheet that has data. One import reads one sheet.
- Q: How do new imported activities start, given that opening hours are not in the import? → A:
  Active, as when added by hand, and the result says how many have no opening hours.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Import rooms from any spreadsheet (Priority: P1)

A new hotel has its 120 rooms in a spreadsheet with its own headings (`Rm`, `Category`, `Flr`). An
admin uploads it, matches `Rm` to room number, `Category` to room type and `Flr` to floor, checks
the file, and imports it. The rooms appear in the rooms list.

**Why this priority**: Nothing else works until a hotel has its rooms, and typing them is the
slowest part of joining the platform.

**Independent Test**: Upload a file with unfamiliar headings, match the columns, import, and
compare the rooms list with the file.

**Acceptance Scenarios**:

1. **Given** a file with unfamiliar headings, **When** it is uploaded, **Then** the user sees every
   column with sample values and a suggested field or none, and nothing is saved.
2. **Given** a file of 120 new rooms with known room types, **When** the matched file is imported,
   **Then** 120 rooms are added, each available and clean, and the result says so.
3. **Given** row 14 names a room type the hotel does not have and the user has not matched that
   name to one, **When** the file is checked or imported, **Then** nothing is saved and row 14 is listed with the reason, along with every
   other wrong row.
4. **Given** a file that would take the hotel over its plan's room limit, **When** it is checked or
   imported, **Then** nothing is saved and the message names the limit and the current number.
5. **Given** 40 rows with the type `DBL`, **When** the user matches `DBL` to "Double Room" once,
   **Then** all 40 rooms get that type.
6. **Given** two hotels, **When** one imports rooms, **Then** the other's rooms, uploads and
   remembered matches are never shown or changed.

---

### User Story 2 - Import activities from any spreadsheet (Priority: P1)

A hotel keeps its activity price list in a spreadsheet. An admin uploads it, matches the name,
category, price and any other columns, and imports it. The activities can then be booked.

**Why this priority**: Activities are what the hotel sells through the platform. It is the other
half of the request.

**Independent Test**: Upload a price list with unfamiliar headings, match the columns, import, and
compare the activities list with the file.

**Acceptance Scenarios**:

1. **Given** a file of 30 new activities with known categories, **When** it is imported, **Then** 30
   activities are added, active and priced in the hotel's main currency, and the result says that
   30 have no opening hours.
2. **Given** a new activity with no price in the file, **When** the file is checked, **Then** the row
   is an error, and the activity is never added as free.
3. **Given** a row whose category the hotel does not have and the user has not matched, **When** the
   file is checked, **Then**
   the row is an error and nothing is saved.
4. **Given** a row whose last available date is before its first, **When** the file is checked,
   **Then** the row is an error, as it is when typed by hand.

---

### User Story 3 - Update existing rooms and activities (Priority: P2)

At the start of a season the hotel changes 25 prices. An admin uploads a sheet with only the
activity names and new prices. The check says "25 will be updated", the admin confirms, and only
the prices change.

**Why this priority**: It makes the import useful after the first setup. The first setup works
without it.

**Independent Test**: Import a file, change some values in it, import it again, and confirm that
only those values changed and no record was duplicated.

**Acceptance Scenarios**:

1. **Given** existing activities and a file with only names and prices, **When** it is imported,
   **Then** the prices change and every other detail stays as it was.
2. **Given** a cell that is empty for an existing record, **When** the file is imported, **Then**
   the stored value is kept, not cleared.
3. **Given** the same file is imported twice, **When** the second import finishes, **Then** no record
   is added or changed and all rows are counted as unchanged.
4. **Given** a file that mixes new and existing rooms, **When** it is checked, **Then** the user sees
   how many will be added, updated and left unchanged before anything is saved.
5. **Given** an existing room that is occupied or out of order, **When** it is updated from a file,
   **Then** its room status and housekeeping status do not change.
6. **Given** an activity update that leaves existing bookings outside its dates or capacity,
   **When** the import finishes, **Then** the bookings are unchanged and the result says how many
   no longer fit.

---

### User Story 4 - Import sales from any POS export (Priority: P2)

A restaurant's POS exports `Check No`, `Description`, `Total` and `Closed At`. Staff upload the
export as it is, match its columns, choose "Food & drinks" for the whole file because the export has
no category, and import it.

**Why this priority**: Sales can already be imported with the template, so this removes daily
copying rather than adding something missing.

**Independent Test**: Import a POS export with unfamiliar headings, and confirm it gives the same
sales as the same data in today's template.

**Acceptance Scenarios**:

1. **Given** a POS export with unfamiliar headings, **When** its columns are matched and it is
   imported, **Then** the sales, guest matches and totals are the same as for the same data in the
   template.
2. **Given** a file with no category column, **When** the user chooses one category for the whole
   file, **Then** every sale gets that category.
3. **Given** a file with the date and the time in two columns, **When** both are matched, **Then**
   they are read together as the time of sale.
4. **Given** a receipt number that was already imported, **When** it is in a later file, **Then** the
   row is skipped and counted. A sale is never updated from a file.
5. **Given** an export with the categories `Restaurant`, `Bar` and `Spa`, **When** the user matches
   the first two to Food & drinks and the third to Activities, **Then** every sale gets the right
   category, and the next export needs no name matching.
6. **Given** today's sales template, **When** it is uploaded filled in, **Then** every column is
   already matched and only a confirmation is needed.

---

### User Story 5 - The next file is already matched (Priority: P3)

Staff import a file from the same system again. It arrives matched the way they left it last time.

**Why this priority**: It turns a repeated import into one confirmation, but each import works
without it.

**Independent Test**: Import a file, upload another with the same headings, and confirm that the
same matches are suggested.

**Acceptance Scenarios**:

1. **Given** a hotel that has imported sales once, **When** it uploads a file with the same headings,
   **Then** every column is suggested as last time, including those left unmatched.
2. **Given** remembered matches for sales, **When** the hotel uploads a rooms file, **Then** the
   sales matches are not used.
3. **Given** an upload the user left before importing, **When** they return within 24 hours, **Then**
   they can reopen or discard it.

---

### Edge Cases

- **The same room number or activity name is in the file twice**: all of those rows are errors.
- **Two activities in the hotel already have the name in the file**: the row is an error, because the
  platform cannot know which one to update.
- **A deleted activity has the name in the file**: it stays deleted and a new activity is added.
- **Room numbers such as `012` or `12.0`**: leading zeros in text are kept, and a whole number in a
  number cell is read as `12`.
- **A file with only room numbers and floors**: existing rooms are updated; a new room number in it
  is an error, because a new room needs a room type.
- **Title lines above the headings**: the user picks the heading row among the first 10 rows, as for
  reservations.
- **A file whose data is on its third sheet**: the user picks that sheet; the others are ignored.
- **Blank or repeated headings**: every column is still listed and can be matched on its own.
- **An amount or date that could mean two things** (`1,200`, `03/04/2026`): the user says how the file
  writes amounts and dates; a value that does not fit is an error, never a guess.
- **A price written in a currency other than the hotel's main one**: the row is an error.
- **An empty, unreadable or too large file**: it is refused with the reason and nothing is kept.
- **Data changed between the check and the import**: the import checks everything again, and its
  result reports what it really did.
- **Two imports of the same rooms at the same moment**: no room is duplicated; the later one updates
  the rooms or is refused with nothing saved.
- **A read-only account** (unpaid subscription): cannot upload, check or import.

## Requirements *(mandatory)*

### Functional Requirements

**Uploading and matching (rooms, activities and sales)**

- **FR-001**: Staff MUST be able to upload any `.xlsx`, `.xls` or `.csv` file of up to 5 MB and 5,000
  data rows, whatever its headings and column order. A larger file MUST be refused with the limit
  named.
- **FR-002**: After an upload, the user MUST see the first 10 rows, every column with its heading (or
  a placeholder) and up to 5 sample values, a suggested field or none, the number of data rows, and
  the fields that can be matched with those that are required.
- **FR-002a**: For a file with several sheets, the user MUST see the sheets' names and be able to pick
  the one to import, starting from the first that has data. Changing it rebuilds what FR-002 shows
  without a new upload. One import reads one sheet, and the limit of 5,000 rows applies to it.
- **FR-003**: The user MUST be able to pick the heading row among the first 10 rows, match each
  column to one field or leave it unmatched, and say how the file writes dates and amounts.
- **FR-004**: Suggestions MUST come first from the hotel's last confirmed matches for the same kind of
  import, then from known headings in English and Arabic. One field MUST NOT be suggested twice.
- **FR-003a**: When the user does not say how dates or amounts are written, day first and a dot decimal
  are used, and the check MUST say which format it assumed for each matched date or amount column.
- **FR-005**: A match MUST be refused, naming each problem, when it gives one field to two columns or
  lacks a required field. Unmatched columns MUST be ignored and named in the result.
  Matches are confirmed, and so remembered, when the file is checked or imported with them.
- **FR-006**: The user MUST be able to choose one value for the whole file, instead of a column, for
  room type, activity category and sale category.
- **FR-007**: An upload MUST stay available for 24 hours to reopen, check, import or discard, and its
  file MUST be deleted when it is discarded or expires. It MUST be visible only to staff of that hotel
  who may run that kind of import.
- **FR-007a**: When a file has names of sale categories, room types or activity categories that the
  platform does not recognize, the user MUST see each different name once, with the number of rows
  that use it, and be able to match it to an existing one. A name left unmatched makes its rows
  errors. Nothing new is created, and the "rooms" sale category cannot be chosen.
- **FR-007b**: Confirmed name matches MUST be remembered per hotel and kind of import and suggested
  for the next file. A name that is the platform's own MUST always mean itself. A remembered match
  to a type or category that no longer exists MUST be ignored.

**Checking and importing (rooms, activities and sales)**

- **FR-008**: Before importing, the user MUST be able to check the file without saving anything. The
  check MUST show how many rows would be added, updated, unchanged or skipped, and every error.
- **FR-009**: An import MUST be all or nothing: if any row is wrong, nothing is saved and every wrong
  row is listed with its row number in the file, its column and the reason.
- **FR-010**: A value MUST follow the same rules as when it is typed by hand, except where this spec is
  stricter: a new activity needs a price (FR-016), a name must point to one activity (FR-017), and a
  price cannot be negative.
- **FR-011**: The result MUST show the numbers added, updated, unchanged and skipped, and stay
  available after the user leaves the page, for as long as the upload does.

**Rooms**

- **FR-012**: Room fields MUST be: room number (required), room type (required for a new room), floor
  and building. Room status and housekeeping status MUST NOT be importable; a new room starts
  available and clean.
- **FR-013**: A row MUST update the hotel's room with the same room number, or add a room when there
  is none. Numbers are compared ignoring case and surrounding spaces.
- **FR-014**: A room type MUST be found by name among the hotel's current types, ignoring case and
  surrounding spaces, or by a matched name (FR-007a). An unknown one is an error; the import never creates a room type.
- **FR-015**: New rooms MUST count toward the plan's room limit. Updated rooms do not count again.

**Activities**

- **FR-016**: Activity fields MUST be: name (required), price (required for a new activity), category,
  description, price basis (per person or per booking), active or not, first and last available date,
  audience, duration in days, and daily capacity.
- **FR-017**: A row MUST update the hotel's activity with the same name, or add one when there is
  none. Names are compared ignoring case and surrounding spaces. More than one existing match is an
  error.
- **FR-018**: A category MUST be found by name among the hotel's categories in the same way. An unknown, unmatched
  one is an error; the import never creates a category.
- **FR-019**: Prices MUST be in the hotel's main currency, which cannot be chosen in the file.
  A price in the file for an activity still priced in the hotel's earlier currency MUST move it to the
  main currency, also when the number is the same.
- **FR-019a**: A new activity MUST be active unless the file says otherwise, and the check and the
  result MUST say how many new activities have no opening hours, so that staff can set them.
- **FR-020**: When updated activities leave existing bookings outside their dates or capacity, the
  bookings MUST NOT change and the result MUST say how many are affected.

**Updating**

- **FR-021**: An update MUST change only fields that are matched and have a value in that row (or a
  value chosen for the whole file). An empty cell MUST NOT clear a stored value.

**Sales**

- **FR-022**: Sales MUST use the same upload, matching and check, with the fields of today's template:
  receipt number, item, category, amount and time of sale (required), and currency, room number and
  booking code (optional). Time of sale MUST be accepted from one column or from a date column and a
  time column.
- **FR-023**: Every other sales import rule of specs 049, 051 and 052 MUST stay: an already imported
  receipt is skipped, a sale is never updated, guests are matched by room and time, a booking code
  pays its booking, and the "rooms" category is refused.
- **FR-024**: The sales template MUST stay available for hotels that have no export of their own.

**Reservations**

- **FR-025**: The reservation import MUST keep its current behaviour, including importing valid rows
  when others are wrong.

**Access, history and language**

- **FR-026**: Importing rooms MUST require permission both to create and to update rooms; importing
  activities, both to create and to update activities; importing sales, the existing permission to
  add sales. There is no new permission.
- **FR-027**: Everything a hotel uploads, matches or imports MUST be invisible to other hotels, and an
  import MUST never read, link to or change another hotel's records.
- **FR-028**: Each import MUST be recorded once in the activity history with who ran it and its
  counts. Each added or changed room and activity MUST also show the change in its own history.
- **FR-029**: An import MUST NOT send staff a separate notice for each record.
- **FR-030**: All screens, errors and results MUST be available in English and Arabic. Arabic digits
  and the names of fixed choices in either language MUST be accepted in files.

### Key Entities

- **Upload**: one file waiting to be matched or imported. It belongs to a hotel, a kind of import
  (rooms, activities or sales) and the person who uploaded it. Holds its columns, samples, expiry and
  the results of its checks and imports.
- **Remembered matches**: one set per hotel and kind of import: heading to field (or unmatched),
  the heading row, and names in cells to the hotel's types or categories, from confirmed files.
- **Room, Room type, Activity, Activity category, Sale** (existing): unchanged. Rooms and activities
  gain a second way to be added and edited.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: An admin can bring in 100 rooms from their own spreadsheet in under 5 minutes, without
  changing the file, when its room types already exist.
- **SC-002**: A file whose headings are all unfamiliar can be imported for rooms, activities and sales
  without any change to the platform.
- **SC-003**: A second file with the same headings needs no matching: 100% of its columns are
  suggested as they were last confirmed.
- **SC-004**: Importing the same file any number of times never creates a duplicate and changes
  nothing after the first.
- **SC-005**: Every wrong row in a file is reported in one check, so a file can be corrected in a
  single pass.
- **SC-006**: A file of 5,000 rows is ready to match within 10 seconds of uploading and is checked or
  imported in under one minute.
- **SC-007**: No failed check or import changes any room, activity or sale.
- **SC-008**: Every reservation import journey, and every sales total from today's template, gives the
  same result as before.

## Assumptions

- "Across the system" means the four imports that exist or are asked for: reservations, sales, rooms
  and activities. Guests, users, room types and other lists are not included.
- Names inside cells are matched only for sale categories, room types and activity categories. Other
  fixed choices (price basis, audience, active or not) must use the platform's names in English or
  Arabic. Reservation imports do not gain name matching.
- Activity opening hours and closed periods are not importable, because they do not fit one cell. An
  update leaves them as they are; a new activity has no such limits until staff set them.
- An import cannot clear a value or delete a record; staff do that by hand.
- The reservation import keeps reading only the first sheet of a file.
- The step-by-step sales import replaces the one-step upload; there is no production data or outside
  user of the old one to keep it for.
- Room types and activity categories are set up first, by hand or through the hotel setup wizard.
- The screens are built in the separate frontend project from a handoff written after the backend is
  finished.
