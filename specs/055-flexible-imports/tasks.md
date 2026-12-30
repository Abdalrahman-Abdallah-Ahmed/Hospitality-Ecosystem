# Tasks: Flexible Imports for Rooms, Activities and Sales

**Input**: Design documents from `specs/055-flexible-imports/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contract](contracts/imports-api.md), [quickstart.md](quickstart.md)

**Tests**: Included, because constitution VIII requires them. Write each story's tests first and see them fail.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different files, no unfinished dependency
- **[Story]**: the user story in spec.md
- Test runs are never parallel to each other: they share the worker databases.
- Every sentence a user reads goes through `__()` with its Arabic in `lang/ar.json`, in the same task, using the term list in `docs/localization.md`.

---

## Phase 1: Setup

- [X] T001 Create the branch `055-flexible-imports` from `main` if the owner has not. Check that Postgres is reachable, then run `tests/Feature/ImportExport` and `tests/Feature/Finance`, one after another (`php artisan test tests/Feature/<Module> --parallel --processes=4`), and note any failure that exists before this work

---

## Phase 2: Foundational

**Purpose**: Upload a file, see its screen, reopen and discard it, for any kind. Every story needs this.

### Shared matching code (research R1). No behavior change

- [X] T002 Create `app/Support/Import/SheetReader.php`: move `normalizeHeader()`, `isBlank()` and the first-rows reading out of `app/Support/Import/Reservations/ImportFileReader.php`, which keeps its public methods and delegates. Add reading the first 30 rows, name and last row of every sheet, up to 20 (R11), and reading all rows of one sheet, keyed by the file's own row number, blank rows left out. In the full read a CSV cell stays text and a spreadsheet cell keeps its type, as `SaleImportFile::reader()` does today
- [X] T003 [P] Create `app/Support/Import/ColumnScreen.php`: the body of `ImportPreviewBuilder::build()` and `ImportColumnSuggester` for any list of fields, known headings and remembered columns. Both reservation classes in `app/Support/Import/Reservations/` keep their public methods and delegate
- [X] T004 [P] Create `app/Support/Import/ColumnMapCheck.php`: the problems of a column map (position outside the file, unknown field, field matched twice, required field missing), taken from `ConfirmReservationImportPreviewRequest::mappingRules()` in `app/Http/Requests/`, which uses it and keeps its guest rules and exact messages
- [X] T005 Run `tests/Feature/ImportExport`. Every reservation import test passes with no test edited (FR-025)

### Tests

- [X] T006 Add helpers to `tests/Pest.php`: `iuFile(array $header, array $rows, ...)` (CSV, and XLSX with several sheets and title lines), `iuUpload()`, `iuCheck()`, `iuImport()` (sends the suggested columns unless given others, then returns the upload read again)
- [X] T007 Create `tests/Feature/ImportExport/ImportUploadTest.php`:
  - `POST /api/imports` answers `201` with the contract's upload shape and saves no record; `422` on a bad kind, an unreadable, empty or over 5 MB file, and a file with no sheet within 5,000 rows, leaving no row or stored file
  - the first sheet with data is chosen; another `sheet` or `header_row` rebuilds the screen without reading the file; blank headings read "Column F"; up to 5 samples
  - the list shows only open uploads of that kind, newest first, without `screen`
  - an expired upload is `410` on show; discard deletes the row and file
  - the prune job deletes expired rows and files, and leaves `queued` and `running` ones
  - `rooms.create` alone gives `403`, with `rooms.update` it is allowed

### Implementation

- [X] T008 Create `database/migrations/2026_12_30_000001_create_import_uploads_and_matches.php` with both tables exactly as in data-model.md: `import_uploads` with index `(hotel_id, kind, expires_at)`, `import_matches` unique on `(hotel_id, kind)`, `hotel_id` cascading, user columns null on delete
- [X] T009 [P] Create `app/Enums/ImportKind.php` (only `rooms` for now, with its permissions and class; US2 and US4 each add their own case, so an unfinished kind is refused) and `app/Enums/ImportUploadStatus.php` (`waiting`, `queued`, `running`, `imported`, `failed`)
- [X] T010 Create `app/Models/ImportUpload.php` and `app/Models/ImportMatch.php`: `BelongsToHotel`, `HasUuids`, no soft deletes, casts, `scopeUnexpired()`, `isExpired()`, `isBusy()` (queued or running)
- [X] T011 Create `app/Support/Import/Kinds/RoomImport.php` with its fields only (US1 adds the rest) and `app/Support/Import/Kinds/KindImport.php`, the base class of each kind: its fields (key, required, required for new, list options), check rows, write checked rows. Add `app/Support/Import/Kinds/CheckedRows.php`, the outcome of a check: counts, errors, unknown and matched names, and the rows to write
- [X] T012 [P] Create `config/imports.php`: limits (5,000 rows, 10 header rows, 30 stored rows, 20 sheets, 24 hours) and known headings per kind in English and Arabic, keyed as `normalizeHeader()` returns them. The disk is `reservation_import.disk`
- [X] T013 Create `app/Policies/ImportUploadPolicy.php` through `allows()`, with every permission of the upload's kind; another hotel's upload is `denyAsNotFound()`
- [X] T014 Create `StoreImportUploadRequest` and `ShowImportUploadRequest` in `app/Http/Requests/`, and `app/Http/Resources/ImportUploadResource.php` with the contract's shape (`screen` left out of the list, null once imported)
- [X] T015 Create `app/Http/Controllers/ImportExport/ImportUploadController.php` with `store`, `index`, `show`, `destroy` (`409` while busy), and its routes under `/api/imports` in the tenant group of `routes/api.php`
- [X] T016 [P] Create `app/Jobs/PruneImportUploadsJob.php` on `QueueLane::DEFAULT`, scheduled hourly in `routes/console.php`
- [X] T017 [P] Add the room field labels to `lang/en/labels.php` and `lang/ar/labels.php`; US2 and US4 add theirs
- [X] T017a Add the new routes and the prune job to `tests/Inventory/entry_points.php`, `JobSuspensionInventoryTest.php` and `PermissionAuthorizationActionsTest.php`, and "keeps one hotel out of another hotel's import uploads (spec 055)" to `TenantIsolationTest.php`, all in `tests/Feature/Invariants/`

**Checkpoint**: A file can be uploaded, shown, reopened and discarded. Nothing can be imported yet.

---

## Phase 3: User Story 1 - Import rooms from any spreadsheet (P1) MVP

**Goal**: A hotel's own spreadsheet becomes its rooms.

**Independent Test**: Upload a file with unfamiliar headings, match the columns, import, and compare the rooms list with the file.

### Tests for User Story 1

- [X] T018 [P] [US1] Create `tests/Feature/ImportExport/RoomImportTest.php`:
  - 120 rows under `Rm`, `Category`, `Flr` become 120 rooms, `available` and `clean`, each with a `created` entry, plus one `hotel.rooms_imported` event with counts and the user as actor; the rooms meter is right
  - `check` saves nothing and gives the same counts; ignored columns are named
  - an unknown type gives an error on each of its rows and one `unknown_names` item with its row count; matching `DBL` once fixes all 40 rows; an own name sent with another match still means itself; another hotel's type id is `422`
  - one type for the whole file works; together with a type column it is `422`
  - several wrong rows are all listed with the file's row numbers and nothing is saved, also with title lines above the header
  - the same number twice in the file (`101` and ` 101 `, `a1` and `A1`) is an error on every such row; `012` as text stays `012`; a number cell `12` is `12`
  - over the plan's room limit: one error with a null row and `limit`, on check and import, nothing saved
  - no staff notice is sent
  - Arabic headings and digits are read, and messages follow `X-Locale`
- [X] T019 [P] [US1] Create `tests/Feature/ImportExport/RunImportJobTest.php`:
  - import answers `202` `queued`; a second import, a check and a discard while busy give `409`, and so does an import after `imported`
  - a job run twice writes once; an exception while writing saves nothing and leaves `failed`; a failed upload can be imported again
  - a room added by someone else after the check is found by the job's own check
  - with the advisory lock held on `pgsql_b`, the job waits (pattern: `tests/Feature/Finance/SaleConcurrencyTest.php`)
  - an upload left `running` by a dead worker is finished by the retry
  - the file is deleted after `imported` and the result stays; the job runs in the hotel's scope and does nothing for a suspended hotel

### Implementation for User Story 1

- [X] T020 [P] [US1] Create `app/Support/Import/Kinds/NameMatcher.php` (research R6): own name if exactly one, then the match sent, then the remembered one, else unknown; compared trimmed and lower case; a remembered value that no longer exists is ignored; `value: null` leaves a name unmatched. Collects unknown and matched names
- [X] T021 [P] [US1] In `app/Models/Room.php`, add `recountingOnce(Hotel $hotel, callable $work)`: holds back the recount in `booted()` and does one at the end, also when the work throws (R3). Cover it in `tests/Feature/Rooms/RoomControllerTest.php`
- [X] T022 [US1] Create `app/Http/Requests/RunImportRequest.php` for check and import, with the contract's body and errors: `ColumnMapCheck`, a required list field met by a column or a whole-file value but not both, `defaults` and `names` values that are the hotel's, sheet and header row in range, at most 5,000 data rows, `410` when expired
- [X] T023 [US1] Create `app/Support/Import/Kinds/RoomImport.php`: fields and matching as in data-model.md; rows checked with the rules of `StoreRoomRequest` (`ModelColumnRules`, built once per file, without rules that query per row); hotel rooms and types loaded once; an existing number is an error until US3; `PlanLimits::assertCanAddRooms($hotel, $new)` inside a transaction, its refusal turned into a file-level error with the breach; writes inside `Room::recountingOnce()`
- [X] T024 [US1] Create `app/Services/Imports/ImportRunner.php`: `check()` reads and checks and stores the result; `import()` does the one transaction of research R4 (`pg_advisory_xact_lock` for hotel and kind, read and check again, stop on errors, write, status `imported`), then deletes the file. The kind writes its own event, never the runner. The result says which formats were `assumed`. A unique violation, or a `DomainRuleException` with status 409, becomes a "changed by someone else" failure. Both save the matches to `import_matches`
- [X] T025 [US1] Create `app/Jobs/RunImportJob.php` on `QueueLane::IMPORTS`: `HasHotel`, `SkipsWhenHotelSuspended`, 3 tries, timeout 300, `failOnTimeout`; runs in `runForHotel()`, `EventLogger::actingAs()` and `Locale::as()` for the user who pressed Import; starts from `queued` or `running`; the hotel's language when the user is gone; `failed()` sets `failed` with a readable error. Follow `app/Jobs/WriteReservationImportJob.php`
- [X] T026 [US1] Add `check` and `import` to `app/Http/Controllers/ImportExport/ImportUploadController.php` and `routes/api.php`; queueing is one conditional update from `waiting` or `failed`, dispatched after commit
- [X] T027 [P] [US1] Name `hotel.rooms_imported` and `hotel.activities_imported` in `lang/en/labels.php` and `lang/ar/labels.php`
- [X] T028 [US1] Add `RunImportJob` and the two routes to the inventories of T017a. Run `tests/Feature/ImportExport`, then `tests/Feature/Rooms`
- [X] T028a [US1] Create `docs/imports-api-documentation.md` for rooms, with the permissions in `docs/staff-roles-api-documentation.md`; US2 and US4 add theirs

**Checkpoint**: Rooms can be imported from any spreadsheet.

---

## Phase 4: User Story 2 - Import activities from any spreadsheet (P1)

**Goal**: A price list becomes bookable activities.

**Independent Test**: Upload a price list with unfamiliar headings, match the columns, import, and compare the activities list with the file.

- [X] T029 [P] [US2] Extend `tests/Feature/ImportExport/AmountParserTest.php`: `price()` allows 0 and refuses negatives; `dot` and `comma` marks; `money()` without a mark gives today's results
- [X] T030 [P] [US2] Create `tests/Feature/ImportExport/ActivityImportTest.php`:
  - 30 new activities are active, in the hotel's main currency, each with its history; `without_hours` is 30; one `hotel.activities_imported` event; no staff notice
  - a new activity without a price is an error; `0` is accepted; `EGP 100` works in an EGP hotel and `USD 100` does not; `1.200,50` needs `comma`
  - an unknown category is an error until matched; two categories with one name count as unknown and either can be chosen; no category at all is allowed
  - price basis, audience and yes/no are read by code or by name in either language, and any other value is an error naming the accepted ones
  - `03/04/2026` follows `date_order`; a last date before the first, `duration_days` outside 1 to 30, and `daily_capacity` below 1 are errors
  - the same name twice in the file is an error; a deleted activity's name adds a new one
- [X] T031 [US2] In `app/Support/Import/AmountParser.php`, add the decimal mark as an optional parameter of `money()` (default dot) and add `price()`
- [X] T032 [US2] Create `app/Support/Import/Kinds/ActivityImport.php`: fields as in data-model.md; the rules of `StoreActivityRequest` and its two traits in `app/Http/Requests/Concerns/`, shared so they are not copied; category through `NameMatcher`; currency set from `Hotel::mainCurrency()`; an existing name is an error until US3, and stays one when two activities have it
- [X] T033 [US2] Run `tests/Feature/ImportExport`, then `tests/Feature/Activities`

**Checkpoint**: Rooms and activities can both be added by import.

---

## Phase 5: User Story 3 - Update existing rooms and activities (P2)

**Goal**: Importing again changes what differs and nothing else.

**Independent Test**: Import a file, change some values, import it again, and confirm that only those values changed.

- [X] T034 [US3] Add to `RoomImportTest.php` and `ActivityImportTest.php` in `tests/Feature/ImportExport/`:
  - names and prices only: 25 prices change, everything else stays; opening hours and closed periods stay
  - an empty cell keeps the stored value; a whole-file value applies to existing records too
  - the same file twice: all `unchanged`, no history entry the second time
  - new and existing together: `check` counts match what the import does
  - an occupied or out-of-order room keeps both statuses; `a1` updates room `A1`; an existing room needs no type in the file
  - updated rooms do not count toward the plan limit, also when the hotel is already at it
  - two activities with the same stored name: the row is an error
  - an activity priced in the hotel's old currency moves to the main one when the file has a price, also the same number, and stays when it has none
  - closing an activity on a booked day leaves the booking and gives `bookings_affected` 1
- [X] T035 [US3] Replace the "already exists" error with updates in `app/Support/Import/Kinds/RoomImport.php`: set only matched fields with a value, `unchanged` when nothing is dirty, only new rooms counted for the limit
- [X] T036 [US3] The same in `app/Support/Import/Kinds/ActivityImport.php`, with `ActivityBookings::noLongerFitting()` after each update; `bookings_affected` counts each booking once
- [X] T037 [US3] Run `tests/Feature/ImportExport`

**Checkpoint**: Rooms and activities are complete.

---

## Phase 6: User Story 4 - Import sales from any POS export (P2)

**Goal**: A POS export is imported as it is.

**Independent Test**: A POS export with unfamiliar headings gives the same sales as the same data in the template.

**Release note**: This phase removes `POST /api/sales/import`. Do not push it to `main` before the new screens are ready.

- [X] T038 [P] [US4] Create `tests/Feature/ImportExport/DateTimeParserTest.php`: a date cell with a time, `2026-12-25 14:30`, `25/12/2026 2:30 PM` with both date orders, separate date and time cells (text and spreadsheet numbers), Arabic digits; a date without a time and an impossible time are refused; the hotel's time zone is used
- [X] T039 [US4] Point `slImport()` in `tests/Feature/Finance/SaleImportTest.php` and the uploads in `HotelCurrencyWritersTest.php`, `SaleControllerTest.php` and `SaleConcurrencyTest.php` (same folder) at the new flow. Keep every case and expected value; only the answer's shape changes (SC-008). Point the read-only check in `tests/Feature/Billing/ReadOnlyAccountTest.php` at `/api/imports`
- [X] T040 [US4] Create `tests/Feature/ImportExport/SaleImportMappingTest.php`: `Check No`, `Description`, `Total`, `Closed At` give the same sales, guests and totals as the template; one category for the whole file; `Restaurant`, `Bar` and `Spa` matched once and remembered; `rooms` can be neither chosen nor matched; `time` or both `date` and `clock_time` is required, and all three together is `422`; a filled-in template arrives fully matched in both languages; a known receipt is `skipped`
- [X] T041 [US4] Create `app/Support/Import/DateTimeParser.php` (R7)
- [X] T042 [US4] Create `app/Support/Import/Kinds/SaleImport.php` from the row checks of `app/Support/Sales/SaleImportFile.php`, unchanged in behavior, with `NameMatcher`, the decimal mark and `DateTimeParser`; it writes through `SaleService::import()`. Its headings come from `SaleImportTemplate::columnsByHeading()` plus `config/imports.php`. Delete `SaleImportFile.php`
- [X] T043 [US4] Remove `import()` from `app/Http/Controllers/Finance/SaleController.php`, its route in `routes/api.php`, `app/Http/Requests/ImportSalesRequest.php` and its line in `tests/Inventory/entry_points.php`. Reword the texts in `app/Support/Sales/SaleImportTemplate.php` that say only the template is accepted
- [X] T044 [US4] Run `tests/Feature/Finance`, `tests/Feature/ImportExport` and `tests/Feature/Billing`, one after another

**Checkpoint**: All three kinds use one flow.

---

## Phase 7: User Story 5 - The next file is already matched (P3)

**Goal**: A repeated import needs one confirmation.

**Independent Test**: Import a file, upload another with the same headings, and see the same matches suggested.

- [X] T045 [US5] Create `tests/Feature/ImportExport/ImportMatchTest.php`: columns in another order are suggested as last time, those left unmatched included; header row, date order and decimal mark come back; a new heading falls back to the known ones; names from an earlier file are kept when a later file lacks them; a remembered name shows `remembered: true` and can be changed or cleared; a deleted type's match is ignored; another kind and another hotel see nothing; a refused mapping changes nothing; reopening an upload shows its last confirmed choices
- [X] T046 [US5] Complete what these tests find missing in `app/Services/Imports/ImportRunner.php`, `app/Support/Import/ColumnScreen.php` and `app/Http/Resources/ImportUploadResource.php`
- [X] T047 [US5] Run `tests/Feature/ImportExport`

---

## Phase 8: Polish

- [X] T048 Check that the invariants of T017a cover all three kinds, and check and import too
- [X] T049 [P] Docs: complete `docs/imports-api-documentation.md`; create `docs/latest-changes-2026-12-30.md`; update `docs/sales-api-documentation.md`, `docs/room-api-documentation.md`, `docs/activity-api-documentation.md`, `docs/history-api-documentation.md` and the permission reference in `docs/staff-roles-api-documentation.md`; add a short Imports paragraph to `CLAUDE.md`; note in `specs/049-simple-sales/spec.md` that FR-013 and the column matching part of FR-029 are superseded by spec 055
- [X] T050 Measure 5,000 new rooms, 5,000 new activities and 5,000 sales, and the upload of a 5,000 row file until its screen is returned (SC-006: 10 s; quickstart 19) with a temporary script on the test database, never the dev one; write the times in `specs/055-flexible-imports/quickstart.md`. If one is over a minute, find the slowest query first
- [X] T051 Run the `/simplify` skill on the changed code
- [X] T052 Run `./vendor/bin/pint` and `composer test`, then go through `specs/055-flexible-imports/quickstart.md`
- [X] T053 Run the `frontend-apply-changes` skill with `specs/055-flexible-imports/frontend-changes.md`

---

## Dependencies & Execution Order

- **Phase 2** blocks every story. T002 to T005 come first: they change working reservation code and are proven before anything is built on them.
- **US1** builds the runner, the job and name matching, so every later story needs it.
- **US2** needs US1. **US3** needs US1 and US2. **US4** needs US1 and T031 (the decimal mark) from US2.
- **US5** is tested with rooms and sales, so it comes after US4. The saving itself is in T024.
- **Polish** comes last. T053 needs the backend finished.

### Parallel opportunities

- Phase 2: T003 and T004 after T002; T009, T011 and T012 together; T016 and T017 once the model exists
- US1: tests T018 and T019; then T020, T021 and T027
- US2: T029 and T030. US4: T038 beside any other test task

```text
# User Story 1, after its tests are written
T020 NameMatcher.php    T021 Room.php recountingOnce()    T027 event names
```

## Implementation Strategy

1. **MVP**: Phases 1 to 3. Rooms can be imported, and it can be released on its own after a clean `composer test`.
2. Add US2, then US3: also safe to release after a clean `composer test`, because nothing existing changes.
3. US4 only together with the frontend.
4. US5 and polish, then the handoff.

Commit or push only when the owner asks.
