# Research: Flexible Imports

Read from the code on 2026-12-30.

## R1. One new flow for three kinds; reservations stay on their own

- **Decision**: One set of endpoints, one table and one job for `rooms`, `activities` and `sales`,
  with one class per kind. The reservation import keeps its endpoints, tables, jobs and results. The
  parts that are the same (header normalizing, reading the first rows, column suggestions, the column
  screen, mapping checks) are pulled out of the reservation classes and used by both.
- **Rationale**: A reservation import saves valid rows, groups rows into bookings, has row outcomes, a
  report and drafts. These three save all or nothing. Merging the two lifecycles would put FR-025 at
  risk for no gain; copying the mapping code would leave two versions of the same rules.
- **Alternatives**: A `kind` on `reservation_import_previews` (its runs are `reservation_imports`, all
  with reservation columns). Three separate flows (three copies).

## R2. Checks run in the request, imports in a job

- **Decision**: `check` answers directly. `import` queues `RunImportJob` on the `imports` lane and the
  screen polls the upload.
- **Rationale**: Measured on this machine against the test database, one record at a time with its
  history entry:

  | Step | Time |
  | --- | --- |
  | Read a 5,000 row, 8 column `.xlsx` | 2.1 s |
  | Create 1,000 rooms | 20.8 s |
  | Create 1,000 activities | 9.7 s |
  | Update 1,000 rooms | 5.6 s |

  Reading and checking fits a request. Writing thousands of records does not. A queued import also
  survives leaving the page (FR-011).
- **Alternatives**: Bulk inserts in the request: fast, but they skip model events, so each record's
  history (FR-028) would need a second writer beside `EventLogger`. Queue the check too: it could wait
  behind a long reservation import in the single `imports` worker.

## R3. The account's rooms are recounted once

- **Decision**: `Room::recountingOnce(Hotel $hotel, callable $work)` holds back the recount in
  `Room::booted()` and does one at the end, in one transaction: work that fails
  saved nothing, so there is nothing to recount.
- **Rationale**: The recount after every room is most of the 20.8 s above. The meter is a recount, not
  an increment, so one at the end gives the same number.

## R4. All or nothing, checked again, one import at a time

- **Decision**: The job does everything in one transaction: take a Postgres advisory transaction lock
  for the hotel and kind, read and check the file again, stop if there is any error, write, and mark
  the upload `imported`. A unique violation, or the `409` rule `SaleService` turns it into, is reported
  as "changed by someone else", nothing saved. A retried job that finds the upload `running` carries on:
  the worker before it died and its transaction was rolled back.
- **Rationale**: Activity names have no unique index, so without a lock two imports could both add the
  same name. Marking `imported` in the same transaction makes a retried job safe: it finds the upload
  finished and stops. An advisory lock does not block the hotel's other work, unlike a lock on the
  hotel row, which every insert with a `hotel_id` waits for.
- **Known limit**: Someone adding an activity by hand at that moment is not covered by the lock, and by
  hand two activities may share a name already. The next import reports that name as an error.
- **Known limit**: Updated rooms stay locked until the import ends: about a second for 150 rooms.
  Adding rooms also holds the account's subscription row, as `PlanLimits` does today.

## R5. The upload is the record; there is no runs table

- **Decision**: `import_uploads` holds its state and latest result. One upload can be checked many times
  and imported once. A failed import can be tried again.
- **Rationale**: All or nothing means one result per file. The lasting record is the activity log.
- **Privacy**: The file is deleted once imported, discarded or expired. The row, with its sample values,
  goes on discard or expiry.

## R6. Names in cells

- **Decision**: For each row a name is resolved in this order: exactly one of the hotel's own (or the
  fixed list, in either language), then the match sent with the request, then the remembered match,
  then an error. `check` returns every unknown name with its row count, and the remembered matches it
  used, so nothing is applied unseen.
- **Rationale**: FR-007a and FR-007b. Names are compared trimmed and in lower case.
- **Found**: Activity categories have no unique name. Two with the same name count as unknown, and the
  user picks one.
- **Format**: Sent as a list of `{ field, name, value }`, not an object keyed by name: a name may hold a
  dot, which Laravel validation reads as nesting.

## R7. Amounts, dates and times

- **Decision**: `decimal_mark` is `dot` (default) or `comma`; the reservation import's `auto` is not
  offered. `AmountParser` gains the mark as a parameter and a `price()` that allows 0. `DateParser`
  is reused with `date_order`. A new `DateTimeParser` reads one cell, or a date cell and a time cell,
  as hotel time, including `2:30 PM`.
- **Rationale**: Today's template documents `1,200.50`, so `dot` keeps its files working. A value that
  does not fit the chosen mark is an error.
- **Currency in a price**: The hotel's own code around the number (`EGP 100`) is dropped; any other is
  an error (FR-019).

## R8. The same rules as typing by hand

- **Decision**: Each row is validated with the rules of `StoreRoomRequest` / `StoreActivityRequest`
  (`ModelColumnRules` plus the activity traits), built once per file. Rules that query per row are left
  out, because names and duplicates are resolved for the whole file at once. Negative prices are
  refused.
- **Plan limit**: `PlanLimits::assertCanAddRooms($hotel, $newRooms)`, which already takes a count. Its
  refusal becomes a file-level error that keeps the breach, so the screen can offer an upgrade.

## R9. Sales

- **Decision**: `SaleImportFile` splits in two: reading moves to the shared reader, and the row checks
  become `SaleImport`, unchanged in behavior. `SaleService::import()` still writes.
  `POST /api/sales/import` is removed; the template endpoint stays, and its headings are known
  headings, so a template file arrives matched.
- **Rationale**: The existing `SaleImportTest` cases then prove SC-008 through the new flow: only its
  upload helper changes.

## R10. Who did it

- **Decision**: The job runs inside `TenantContext::runForHotel()`, `EventLogger::actingAs($uploader)`
  and `Locale::as()` with the user who pressed Import. The import is one `hotel.rooms_imported`,
  `hotel.activities_imported` or `hotel.sales_imported` event with its counts; rooms and activities
  also keep their own `created` / `updated` entries.
- **Impersonation**: The entries name the hotel user, as for every job a session starts (spec 027, R8).

- **One event each**: each kind writes its own event inside its write step, so sales keep the one
  `SaleService::import()` already writes. The runner writes none.
- **Permission** is checked when Import is pressed, not again in the job. When that user is gone by then,
  the messages are in the hotel's language.

## R11. Sheets

- **Decision**: The first 30 rows of each sheet, its name and its last row are stored at upload, for up
  to 20 sheets. Changing sheet or header row never reads the file again.
- **Limit**: 5,000 data rows, on the chosen sheet. The upload is refused only when no sheet fits; the
  chosen one is judged at check and import.
