---

description: "Task list for simple sales"
---

# Tasks: Simple Sales

**Input**: Design documents from `specs/049-simple-sales/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/sales-api.md](contracts/sales-api.md), [quickstart.md](quickstart.md)

**Tests**: Required (constitution VIII). Write a story's tests first and see them fail.

**Organization**: One phase per user story, in priority order: US1, US2, US3 (P1), US4, US5 (P2). Then a handoff to a frontend session, which builds the screens for all of them.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different files, no dependency on an unfinished task
- **[Story]**: the user story in spec.md

Rules for every task: only `SaleService` writes sales; name the hotel in every query that leaves the tenant scope; run one test run at a time; never edit a shipped migration; change an invariant test only to swap the old ledger for sales, never to weaken it. Never edit `D:\ecosystem-frontend`, except the handoff in `doc\backend-handoff\`.

---

## Phase 1: Setup

- [X] T001 Create branch `049-simple-sales` from `main`, start Postgres with `docker compose -f .postgres/compose.yaml up -d`, and run `composer test` once to confirm a green baseline
- [X] T002 Count the rows of `transactions` in the local development database (read only). If there are any, show the user what they are and ask before T005 is run there

---

## Phase 2: Foundational (blocks every story)

**Purpose**: Replace the ledger with an empty `sales` table, with the application still working and the switch off.

- [X] T003 [P] Create `app/Enums/SaleCategory.php` (`activities`, `spa`, `restaurant`, `bar`, `room_service`, `shop`, `transport`, `laundry`, `other`) and `app/Enums/SaleSource.php` (`manual`, `booking`, `import`)
- [X] T004 [P] In `app/Enums/Permission.php`, replace the three `TRANSACTIONS_*` cases with `SALES_VIEW = 'sales.view'`, `SALES_ADD = 'sales.add'` and `SALES_VOID = 'sales.void'`, in alphabetical group order and not in `employeeDefaults()`. In `app/Support/Setup/PresetCatalog.php` give the Supervisor preset `SALES_VIEW` in place of `TRANSACTIONS_VIEW`
- [X] T005 Create `database/migrations/2026_12_25_000001_replace_transactions_with_sales.php`: drop `transactions`, create `sales` with every column, check and index in data-model.md. Checks: `amount > 0`; `void_reason` set exactly when `voided_at` is. Unique `(booking_id) where voided_at is null`; unique `(hotel_id, receipt_number)` including voided rows. `down()` drops `sales` only and says so
- [X] T006 Create `app/Models/Sale.php` (`BelongsToHotel`, `HasUuids`, `Filterable`, `RecordsEvents`; no `SoftDeletes`): casts, relations to stay, guest, room, booking, creator and voider, scopes `active()` and `voided()`. An update may only set `voided_at`, `voided_by_user_id` and `void_reason`, and only once; a delete is refused. Voiding is logged as `sale.voided`
- [X] T007 In `app/Models/Booking.php`, `Stay.php`, `Guest.php`, `Hotel.php` and `Activity.php`, remove `transactions()`. Add `sales()` to `Hotel`, and `activeSale()` (has one, not voided) and `canBePaid()` (status `confirmed`, `realised` or `no_show`, charge model settles, no active sale) to `Booking`
- [X] T008 Rename the switch: `config/features.php` (`sales`, `FEATURE_SALES`, default false), `app/Support/Features.php` (`SALES`), `.env.example`, `sales_enabled` in `app/Http/Resources/HotelResource.php`, and the group check in `app/Http/Controllers/Core/PermissionController.php`
- [X] T009 In `app/Services/Reports/ConversionReport.php` and `app/Http/Controllers/Recommendations/AnalyticsController.php`, compute `settlement_rate`, `settled_value` and `settled_value_by_currency` from active sales, loading them once instead of one query per booking. Keep the field names and leave them out while the switch is off
- [X] T010 Remove the old ledger: `app/Models/Transaction.php`, `app/Enums/TransactionSource.php`, `app/Services/TransactionService.php`, `app/Services/TransactionAttributionService.php`, `app/Imports/TransactionsImport.php`, `app/Policies/TransactionPolicy.php`, `app/Http/Controllers/Finance/TransactionController.php`, `app/Http/Requests/ImportTransactionsRequest.php`, `app/Http/Requests/ReverseTransactionRequest.php`, `app/Http/Resources/TransactionResource.php`, its routes in `routes/api.php`, `linkSettlement()` in `app/Services/BookingService.php`, and the `transactions` key in `BookingResource`, `StayResource` and `GuestResource`. Replace `transaction` with `sale` in `app/Support/Audit/HistorySubjects.php`, and correct comments that mention the ledger in `BookingService`, `Booking`, `BookingStatus` and `ChargeModel`
- [X] T011 [P] In `app/Enums/MeterFeature.php`, rename the case to `SALE_ROWS_IMPORTED` with the label "Sale rows imported". Keep the stored code `transaction_rows_imported`, with a comment saying why
- [X] T012 [P] Create `app/Support/Stays/RoomOccupancy.php` (research R4): for one hotel and a period, load the stays that overlap it and their `stay.room_moved` events in two queries. Answer (a) the room of a stay at a moment: `from_room` of the first move after it, else the current room; (b) the one stay in a room number at a moment, or null when there is none or more than one. A stay counts from `checked_in_at` to `checked_out_at`, open-ended while in house
- [X] T013 Update the shared tests: in `tests/Pest.php` replace `wp5Transaction()` with `makeSale()`, which creates through the `Sale` model, and the `Transaction::class` fixture with `Sale::class`. Move `tests/Feature/Activities/BookingTest.php`, `tests/Feature/Recommendations/ConversionAnalyticsTest.php`, `tests/Feature/Recommendations/RecommendationOutcomeTest.php`, `tests/Feature/Core/StaffRoleControllerTest.php` and `tests/Feature/Invariants/CostVisibilityTest.php` to sales, and set `features.sales` in every test that set `features.transactions`. Remove the reversal and import cases from `tests/Feature/Core/EventLogTest.php` and `tests/Feature/AiPlatform/UsageMeteringTest.php`; T040 and T047 bring them back for sales
- [X] T014 Delete the five files `tests/Feature/Finance/Transaction*Test.php` and create `tests/Feature/Finance/SaleModelTest.php`: the model refuses an edit, a second void and a delete; the database refuses a zero amount, a void with no reason and a second active sale for one booking, and allows a new one after a void
- [X] T015 [P] Create `tests/Feature/Reservations/RoomOccupancyTest.php`: before check-in, after check-out, guests in sequence, still in house, two stays fitting at once, a guest moved once and twice (before, between and after the moves), another hotel's room with the same number
- [X] T016 Search `app`, `config`, `routes`, `database/seeders` and `tests` for `App\Models\Transaction`, `TransactionService`, `features.transactions`, `transactions_enabled`, `transactions.` permissions and `/transaction` routes, and fix what is left. Then run `composer test`

**Checkpoint**: The old ledger is gone, nothing refers to it, and the full suite is green.

---

## Phase 3: User Story 1 - Add a sale and see it in the list (Priority: P1) MVP

**Goal**: Staff add a sale by hand, with or without a guest, and see it in the list and in detail.

**Independent Test**: Add one sale with a guest and one without; both are listed with the right details.

### Tests

- [X] T017 [P] [US1] Create `tests/Feature/Finance/SaleControllerTest.php`, adding: with and without a stay; defaults for time, currency and creator; a time with no offset read as hotel time; zero, negative, three-decimal and non-numeric amounts, an unknown category and a future time each `422` on that field; a stay that does not cover the time or belongs to another hotel `422`; a moved guest gets the room they had at that time; a submitted `hotel_id` ignored
- [X] T018 [US1] In `tests/Feature/Finance/SaleControllerTest.php`, add viewing: default month, `from`/`to`, category, `guest_id`, `no_guest`, both together `422`, `voided`, sort, search by item, receipt number and guest name, detail body, `stay-options` by name and by room number for now and for a past time, at most 20, and another hotel's sales never listed or opened

### Implementation

- [X] T019 [P] [US1] Create `app/Policies/SalePolicy.php` with `ChecksPermissions`: `viewAny` and `view` (`SALES_VIEW`), `create` (`SALES_ADD`), `void` (`SALES_VOID`); `update`, `delete`, `restore` and `forceDelete` are a hard `return false`
- [X] T020 [US1] Create `app/Services/Sales/SaleService.php` with `add()`: time defaults to now and currency to the hotel's; the stay must be this hotel's and cover the time; guest and room come from the stay through `RoomOccupancy`; source `manual`; creator is the current user
- [X] T021 [P] [US1] Create `app/Http/Requests/StoreSaleRequest.php` (`item` required, max 255; `category` in `SaleCategory`; `amount` required, greater than 0, at most 2 decimals, at most 9999999999.99; `currency` three letters; `sold_at` a date, not in the future; `stay_id` uuid) and `app/Http/Requests/SaleIndexRequest.php` (the shared and list-only parameters of the contract; `guest_id` with `no_guest` refused)
- [X] T022 [P] [US1] Create `app/Http/Resources/SaleResource.php` with exactly the body in the contract. Guest, room, booking and people are short records only, never full resources
- [X] T023 [US1] Create `app/Support/Sales/SaleQuery.php`: the one filtered query for list and totals. `from` and `to` are hotel days turned into a half-open UTC range, defaulting to this month in the hotel's time zone; category, guest, no guest and search
- [X] T024 [US1] Create `app/Http/Controllers/Finance/SaleController.php` with `index`, `show`, `store` and `stayOptions` (default sort `-sold_at`, relations loaded, returns through `apiResponse()`), and register the routes in `routes/api.php` inside `feature:sales`, fixed paths before `/sales/{sale}`
- [X] T025 [US1] Add the four routes to `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php` and, where the generic checks cannot drive them, to `tests/Inventory/entry_points.php` with the test that covers them

**Checkpoint**: Run `tests/Feature/Finance`. US1 works through the API.

---

## Phase 4: User Story 2 - Mark a booking as paid (Priority: P1)

**Goal**: One click turns a booking's payment into a linked sale, once.

**Independent Test**: Pay a payable booking; it shows Paid and has one linked sale.

### Tests

- [X] T026 [P] [US2] Create `tests/Feature/Finance/SalePaymentTest.php`: confirmed, attended and no-show can be paid; pending, cancelled and included are `422`; already paid is `409`; amount defaults to the expected value, can be changed, and is required when there is none; item, guest, stay, currency and category `activities` come from the booking; booking status and expected value do not change; a paid booking that is cancelled stays paid; another hotel's booking is `404`; `403` without `sales.add` and without `bookings.view`
- [X] T027 [P] [US2] Create `tests/Feature/Finance/SaleConcurrencyTest.php`, following `tests/Feature/Activities/BookingStatusConcurrencyTest.php`: two connections pay one booking at once and one sale results; a payment and a cancellation at once never leave a sale made after the cancellation

### Implementation

- [X] T028 [US2] Add `payBooking()` to `app/Services/Sales/SaleService.php`: in one database transaction, `BookingService::lock()`, check `canBePaid()`, insert with source `booking`. A unique-index refusal gives the same "already paid" answer. The booking row is never written
- [X] T029 [US2] Create `app/Http/Requests/PayBookingRequest.php` (`amount` with the same rule as T021, `sold_at` not in the future) and add `pay` to `app/Http/Controllers/Finance/SaleController.php` with route `POST /booking/{booking}/pay` inside `feature:sales`. Authorize `create` on `Sale` and `view` on the booking
- [X] T030 [US2] In `app/Http/Resources/BookingResource.php`, while the switch is on and the relation is loaded, return `paid` and `can_be_paid`, and `sale_id` only for users with `sales.view`. Load it once per request in `app/Http/Controllers/Activities/BookingController.php` and in `Booking::loadForDisplay()`; test that the list's query count does not grow with its rows
- [X] T031 [US2] Add the route to `tests/Feature/Invariants/PermissionAuthorizationActionsTest.php` and `tests/Inventory/entry_points.php` as needed

**Checkpoint**: Run `tests/Feature/Finance` and `tests/Feature/Activities`.

---

## Phase 5: User Story 3 - See what the hotel earned (Priority: P1)

**Goal**: Totals by currency and category for the same filters as the list.

**Independent Test**: Totals over several categories, dates and currencies equal a hand calculation.

- [X] T032 [P] [US3] Create `tests/Feature/Finance/SaleSummaryTest.php`: two currencies, three categories and one voided sale against hand-calculated totals; every shared filter gives totals equal to the listed active sales; 00:30 hotel time on the 1st falls in that month for a hotel that is not in UTC, and a sale at the end of the last day is included; no sales gives an empty `currencies`; another hotel's sales never count
- [X] T033 [US3] Add `summary` to `app/Http/Controllers/Finance/SaleController.php` with route `GET /sales/summary`: `SaleQuery` plus `active()`, grouped by currency and category in one database query, amounts as two-decimal strings, body as in the contract, `viewAny` policy
- [X] T034 [US3] Add the route to `tests/Feature/Invariants/PermissionAuthorizationResourcesTest.php`, and extend `tests/Feature/Recommendations/ConversionAnalyticsTest.php`: a voided sale does not count in the settlement rate or value

**Checkpoint**: All P1 stories work through the API.

---

## Phase 6: User Story 4 - Void a mistake (Priority: P2)

**Goal**: A wrong sale is cancelled with a reason and stops counting everywhere.

**Independent Test**: Void a booking's sale; the totals, the booking and the sale's details all change.

- [X] T035 [P] [US4] Create `tests/Feature/Finance/SaleVoidTest.php`: reason required, max 500; reason, person and time returned; out of the summary but still listed; the booking is no longer paid and can be paid again; a second void is `409` and keeps the first reason; `403` without `sales.void`; another hotel's sale is `404`
- [X] T036 [US4] Add `void()` to `app/Services/Sales/SaleService.php`: lock the sale row, refuse one already voided, set the three void columns
- [X] T037 [US4] Create `app/Http/Requests/VoidSaleRequest.php` and add `void` to `app/Http/Controllers/Finance/SaleController.php` with route `POST /sales/{sale}/void`
- [X] T038 [US4] In `tests/Feature/Finance/SaleConcurrencyTest.php`, add two voids of one sale at once: one succeeds and its reason stays
- [X] T039 [US4] Add the route to `tests/Feature/Invariants/PermissionAuthorizationActionsTest.php` and `tests/Inventory/entry_points.php` as needed
- [X] T040 [US4] In `tests/Feature/Core/EventLogTest.php`, add: `sale.created` and `sale.voided` with actor and reason, readable at `GET /api/history/sale/{id}`

**Checkpoint**: Run `tests/Feature/Finance` and `tests/Feature/Core`.

---

## Phase 7: User Story 5 - Import sales from a POS (Priority: P2)

**Goal**: A filled-in template adds all its sales or none, and never adds one twice.

**Independent Test**: Upload a correct file, the same file again and a file with errors, and compare with the list.

### Tests

- [X] T041 [P] [US5] Create `tests/Feature/ImportExport/AmountParserTest.php`, beside `ReservationImportNormalizationTest.php`: `1200.50`, `1,200.50`, `1,200` and Arabic digits are read; `1.200,50`, `12,50`, `EGP 500`, `1,20` and blank are refused. The existing reservation import tests must stay green unchanged
- [X] T042 [US5] Create `tests/Feature/Finance/SaleImportTest.php`: 200 rows with 185 matched; the same file again adds nothing; every wrong row listed with row, column and message and nothing saved; missing column, empty file and 5,001 rows refused; receipt repeated in the file, already imported, and already imported but voided; receipt with leading zeros kept; time with no time part, day-first text and a future time refused; date cell and text both read as hotel time; unknown room refused, empty room gives no guest; sales before and after a room move; booking code pays the booking, and an unknown, unpayable or already paid one, two rows with one code, and a different currency are errors; one summary event and one usage event; `403` without `sales.add`; another hotel's rooms, bookings and receipts never matched
- [X] T043 [US5] In `tests/Feature/Finance/SaleConcurrencyTest.php`, add two uploads of one file at once: no sale is doubled and the refused one is `409` with nothing saved

### Implementation

- [X] T044 [US5] Create `app/Support/Import/AmountParser.php` by moving `markedAmount()` out of `app/Support/Import/Reservations/RowNormalizer.php`, and use it in both places. A sale amount uses the dot as decimal mark, at most two decimals, greater than 0
- [X] T045 [P] [US5] Create `app/Support/Sales/SaleImportTemplate.php`: an `.xlsx` with the eight headers of the contract, all columns formatted as text, and a second sheet with each column's format, the category list, and the warning that a booking already marked as paid needs its booking code to avoid being counted twice
- [X] T046 [US5] Create `app/Support/Sales/SaleImportFile.php`: read the first sheet, match headers with `ImportFileReader::normalizeHeader()`, drop trailing blank rows, enforce 5,000 rows, then check every row in the order of research R8 and return rows to save, skipped count and all errors. Load receipts, rooms, bookings and occupancy once for the whole file, never per row
- [X] T047 [US5] Add `import()` to `app/Services/Sales/SaleService.php`: in one database transaction, lock the named bookings in id order, check them again, insert in chunks of 500 with source `import`, and answer a unique-index refusal as a conflict with nothing saved. Write one `sales_imported` event on the hotel with the counts, and one `SALE_ROWS_IMPORTED` usage event. Add its case back to `tests/Feature/AiPlatform/UsageMeteringTest.php`
- [X] T048 [US5] Create `app/Http/Requests/ImportSalesRequest.php` (`file` required, `xlsx,xls,csv,txt`, max 5120 KB) and add `import` and `template` to `app/Http/Controllers/Finance/SaleController.php` with routes `POST /sales/import` and `GET /sales/import/template`; `200`, `422` and `409` bodies as in the contract
- [X] T049 [US5] Add both routes to `tests/Feature/Invariants/PermissionAuthorizationActionsTest.php` and replace `POST api/transaction/import` in `tests/Inventory/entry_points.php`
- [X] T050 [US5] Time a 5,000-row import with rooms and booking codes once, locally. It must finish in under one minute; write the result in quickstart.md

**Checkpoint**: Every story works through the API.

---

## Phase 8: Backend finish

- [X] T051 [P] Create `tests/Feature/Finance/SalesFeatureFlagTest.php`, carrying over what still applies from the old flag test: off by default; every sales route `404` for every role; no `paid`, `can_be_paid` or `sale_id` on bookings; no settlement figures; the `sales` group hidden from `GET /api/permissions`; `sales_enabled` follows the setting and cannot be changed through the hotel; bookings and stays work as before and write no sale
- [X] T052 [P] Add sales to `tests/Feature/Invariants/TenantIsolationTest.php` and check that a read-only account can list sales but gets `402` on add, pay, import and void
- [X] T053 [P] Replace `docs/transaction-api-documentation.md` with `docs/sales-api-documentation.md`, and update `docs/staff-roles-api-documentation.md` (permission reference), `docs/booking-entity-documentation.md`, `docs/hotel-api-documentation.md`, `docs/conversion-analytics-api-documentation.md`, `docs/history-api-documentation.md`, `docs/stays-api-documentation.md` and `docs/usage-metering-api-documentation.md`
- [X] T054 [P] Create `docs/latest-changes-2026-12-25.md` with every item under Changed and Removed in the contract, including that roles must be granted the new permissions again
- [X] T055 [P] Update `CLAUDE.md`: the module list, the permission example `transactions.reverse`, the `Finance/` row, and a short rule that only `SaleService` writes sales and that Paid is never stored on a booking
- [X] T056 Run the `/simplify` skill on the changed code, then `./vendor/bin/pint` and `composer test`

---

## Phase 9: Frontend handoff

**Status 2026-12-25**: T058 to T064 are written but not finished. A backend session may not change the frontend repo, so a frontend session completes and checks them from the handoff of T057.

**Prerequisite**: Phase 8 is green.

- [X] T057 Run the `frontend-apply-changes` skill: it writes the handoff into `D:\ecosystem-frontend\doc\backend-handoff\` from [frontend-changes.md](frontend-changes.md) and sends it to a frontend session. Never edit frontend code from this session

T058 to T064 moved to [frontend-changes.md](frontend-changes.md); the frontend session does them.

---

## Phase 10: Verification

**Prerequisite**: the frontend session has reported that it is finished.

- [ ] T065 Walk through "By hand, with the frontend" in quickstart.md with `FEATURE_SALES=true` in the local `.env` only. Fix backend problems here; send frontend problems to the frontend session
- [ ] T066 Show the result to the owner. Ask separately about committing, and about switching the feature on. Only if the owner approves switching it on, amend `.specify/memory/constitution.md` (MVP Boundary, rule 19) and D11 in `docs/AI_Hospitality_Ecosystem_Implementation_Plan_v1_0.md` (research R11)

---

## Dependencies & Execution Order

- **Phases 1 and 2** block everything. T003 and T004 come before T005 to T010; T013 to T016 come after T010.
- **US1** needs Phase 2. **US2** and **US3** need US1 (service, controller and `SaleQuery`) but not each other.
- **US4** needs US1; its booking checks need US2. **US5** needs US1 and US2 (booking codes).
- **Phase 8** needs all stories; **Phase 9** needs Phase 8; **Phase 10** is last.

```text
Setup → Foundational → US1 ─┬→ US2 ─┬→ US4 ─┐
                            └→ US3  └→ US5 ─┴→ Backend finish → Frontend handoff → Verification
```

### Parallel opportunities

- Phase 2: T003 with T004; T011 with T012 after T003 to T005; T015 with T014.
- US1: T019, T021 and T022. US2: T026 and T027. US5: T041 and T045.
- Phase 8: T051 to T055.
- `SaleService.php`, `SaleController.php` and `routes/api.php` are shared by all stories, so their tasks never run in parallel.
- Writing can be parallel; **test runs cannot**, because they share databases.

```text
# US1, after T018:
T019 app/Policies/SalePolicy.php
T021 app/Http/Requests/StoreSaleRequest.php, SaleIndexRequest.php
T022 app/Http/Resources/SaleResource.php
```

## Implementation Strategy

**Smallest useful version**: Phases 1 to 3. Staff can record and list sales.

**First version worth showing**: all three P1 stories. It answers both halves of the main purpose: what guests bought and what the hotel earned.

**Then** US4 and US5, the backend finish and the frontend handoff. The switch stays off throughout, so stopping after any checkpoint is safe.
