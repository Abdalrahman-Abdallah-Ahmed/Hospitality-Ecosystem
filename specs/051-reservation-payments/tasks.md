---

description: "Task list for reservation payments"
---

# Tasks: Reservation Payments

**Input**: Design documents from `specs/051-reservation-payments/`

**Prerequisites**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/reservation-payments-api.md](contracts/reservation-payments-api.md), [quickstart.md](quickstart.md)

**Tests**: Required (constitution VIII). Write a story's tests first and see them fail.

**Organization**: One phase per user story: US1 and US2 (P1), then US3 (P2).

## Format: `[ID] [P?] [Story] Description`

- **[P]**: different files, no dependency on an unfinished task
- **[Story]**: the user story in spec.md

Rules for every task: only `SaleService` writes sales; the balance is worked out, never stored; name the hotel in every query that leaves the tenant scope; never edit a shipped migration or weaken an invariant test; do not edit `D:\ecosystem-frontend`.

---

## Phase 1: Setup

- [X] T001 Create branch `051-reservation-payments` from `main` and start Postgres with `docker compose -f .postgres/compose.yaml up -d`. `main` was last tested before the merge of spec 050's commit, so run `composer test` once for a green baseline. (The owner said to skip the baseline run; the full run is in T023.)

---

## Phase 2: Foundational (blocks every story)

- [X] T002 [P] In `app/Enums/SaleCategory.php`, add `ROOMS = 'rooms'` and a `typed()` method returning the three categories a person may choose (`activities`, `food_drinks`, `other`); `list()` names only those. In `app/Enums/SaleSource.php`, add `RESERVATION = 'reservation'`. Create `app/Enums/ReservationPaymentStatus.php` (`not_paid`, `partly_paid`, `paid`)
- [X] T003 Create `database/migrations/2026_12_26_000003_add_reservation_payments_to_sales.php`: `reservation_id` uuid null on `sales`, foreign key to `reservations` with no delete action, index `(reservation_id)`; check that `category = 'rooms'` exactly when `reservation_id` is set; check that `booking_id` and `reservation_id` are not both set. `down()` removes them. It may only be `NO ACTION`, not `RESTRICT` or `SET NULL` (research R7)
- [X] T004 In `app/Models/Sale.php`, add `reservation_id` to `$fillable` and `eventLoggedAttributes()`, and `reservation()` including soft-deleted reservations. In `app/Models/Reservation.php`, add `payments()` (its sales, newest first) and a scope that loads the active total as `paid_amount` with one `withSum`
- [X] T005 Create `app/Support/Sales/ReservationBalance.php` from a value, a paid total and a status: `paid`, `left` (value − paid, never below 0; null when the value is 0 or null), `status` and `canBePaid` as in the table in data-model.md. Compare in whole cents
- [X] T006 [P] Create `tests/Feature/Finance/ReservationBalanceTest.php`: every cell of that table, `0.10 + 0.20` of `0.30` is `paid`, and paid above the value gives left `0.00`, `paid` and not payable
- [X] T007 [P] In `tests/Feature/Finance/SaleModelTest.php`, add: the database refuses `rooms` without a reservation, another category with one, and a sale with both a booking and a reservation; removing a whole hotel that has payments still works. Extend `makeSale()` in `tests/Pest.php` so `reservation_id` sets the category `rooms`

**Checkpoint**: Migration, enums and balance are in place; nothing is visible yet.

---

## Phase 3: User Story 1 - Record a payment on a reservation (Priority: P1) MVP

**Goal**: Staff record a deposit and later the rest, each as a Rooms sale, never more than what is left.

**Independent Test**: Record 200 and then the rest of 600; two Rooms sales exist and nothing is left.

### Tests

- [X] T008 [P] [US1] Create `tests/Feature/Finance/ReservationPaymentTest.php`: 200 then no amount gives 400; item "Reservation {code}", category, source, currency, primary guest and `reservation` in the answer; 500 with 400 left is `422` naming 400.00; nothing left is `409`; value 0 needs an amount and has no limit; every status but cancelled is accepted and none changes; a time without an offset is hotel time and a future one is `422`; zero, negative and three-decimal amounts are `422`; `403` without `sales.add` and without `reservations.view`; another hotel's reservation is `404`
- [X] T009 [P] [US1] In `tests/Feature/Finance/SaleConcurrencyTest.php`, add: two connections pay the last 400 and one sale results; a payment waiting on a cancellation, and on a lowered value, is decided on what was committed

### Implementation

- [X] T010 [US1] Add `payReservation()` to `app/Services/Sales/SaleService.php`: in one database transaction, lock the reservation row, read its active total, refuse a cancelled reservation (`422`), nothing left (`409`) and an amount above what is left (`422` on `amount`, "Only 400.00 USD is left to pay."), then create the sale. Default amount: what is left
- [X] T011 [US1] Create `app/Http/Requests/PayReservationRequest.php` (`amount` nullable with `StoreSaleRequest::AMOUNT`, `sold_at` nullable date) and add `payReservation` to `app/Http/Controllers/Finance/SaleController.php` with route `POST /reservation/{reservation}/payments` inside `feature:sales` in `routes/api.php`. Authorize `create` on `Sale` and `view` on the reservation
- [X] T012 [US1] In `app/Http/Resources/SaleResource.php`, add `reservation` as `{ id, code }` or null, and load it in `RELATIONS`
- [X] T013 [US1] In `app/Support/Reservations/ReservationCreator.php`, refuse a different `currency` with `422` right after `update()` takes its row lock, while an active payment exists. Test it in `tests/Feature/Finance/ReservationPaymentTest.php` through the staff endpoint and the Admin AI's update, and that it is allowed once the payment is voided

**Checkpoint**: Run `tests/Feature/Finance` and `tests/Feature/Reservations`.

---

## Phase 4: User Story 2 - See and correct what was paid (Priority: P1)

**Goal**: The reservation shows its balance and payments, and a voided payment raises what is left.

**Independent Test**: Record two payments, void one, and check the balance and the list.

- [X] T014 [US2] In `tests/Feature/Finance/ReservationPaymentTest.php`, add: `payment` on the list, the detail and the answers to create, update, check-in, check-out, no-show and room assignment; status and amounts after paying, voiding and changing the value; `payments` on the detail only, newest first, voided ones included, and absent without `sales.view`; neither key on reservations nested in a stay, task or recommendation; the list takes the same number of queries for 1 and 20 reservations; a deposit stays after cancelling and after deleting, and its sale still shows the code
- [X] T015 [US2] In `app/Http/Resources/ReservationResource.php`, add `payment` (`status`, `paid`, `left`, `can_be_paid`) through `ReservationBalance` when `paid_amount` is loaded, and `payments` as `SaleResource` when loaded
- [X] T016 [US2] Load `paid_amount` only while sales are on, in one shared place, for every answer in T014: `app/Http/Controllers/Reservations/ReservationController.php`, `app/Http/Controllers/Concerns/HandlesFrontDeskActions.php` and `app/Http/Controllers/Rooms/RoomController.php`. Load `payments` in `show` only, for users with `sales.view`. The export is unchanged

**Checkpoint**: Run `tests/Feature/Finance`, `tests/Feature/Reservations` and `tests/Feature/Rooms`.

---

## Phase 5: User Story 3 - See room income in Sales (Priority: P2)

**Goal**: Rooms appears in the list, filter and totals, and only through reservations.

**Independent Test**: Payments on two reservations equal the Rooms total for their dates.

- [X] T017 [P] [US3] In `tests/Feature/Finance/SaleSummaryTest.php`, add: Rooms in the totals and with `category=rooms`; a March deposit for a May stay counts in March; a voided payment does not count; `search` with the reservation's code finds its payments
- [X] T018 [P] [US3] In `tests/Feature/Finance/SaleControllerTest.php` and `tests/Feature/Finance/SaleImportTest.php`, add: `rooms` is refused with "Record room payments on the reservation, with Mark as paid."; the template and the import's messages do not offer it
- [X] T019 [US3] Refuse `rooms` with that message in `app/Http/Requests/StoreSaleRequest.php` and `app/Support/Sales/SaleImportFile.php`, using `SaleCategory::typed()`. `app/Http/Requests/SaleIndexRequest.php` keeps accepting it as a filter

**Checkpoint**: All stories work through the API.

---

## Phase 6: Backend finish

- [X] T020 [P] In `tests/Feature/Finance/SalesFeatureFlagTest.php`, add: while off, the new route is `404`, reservations have no `payment` or `payments`, and creating, editing, checking in and checking out work as before. In `tests/Feature/Billing/ReadOnlyAccountTest.php`, add `402` for the new route
- [X] T021 [P] Add the route to `tests/Feature/Invariants/PermissionAuthorizationActionsTest.php`, and to `tests/Inventory/entry_points.php` only if the generic checks cannot drive it. Check that the concierge's and the advisor's reservation tools and the voucher show no payment
- [X] T022 [P] Update `docs/sales-api-documentation.md`, `docs/reservations-api-documentation.md` and `docs/staff-roles-api-documentation.md`, create `docs/latest-changes-2026-12-26.md`, and add one line to the Sales paragraph of `CLAUDE.md`: a reservation is paid in parts, `ReservationBalance` is the only place that works out its balance
- [X] T023 Run the `/simplify` skill on the changed code, then `./vendor/bin/pint` and `composer test`

---

## Phase 7: Frontend and verification

- [X] T024 Run the `frontend-apply-changes` skill, which reads [frontend-changes.md](frontend-changes.md) and hands the screens to a frontend session
- [ ] T025 With the screens done, follow the three stories in [spec.md](spec.md) with `FEATURE_SALES=true` in the local `.env`, and send any screen problem back to the frontend session. Then ask the owner about committing and merging

---

## Dependencies & Execution Order

```text
Setup → Foundational → US1 → US2 ─┐
                          └→ US3 ─┴→ Backend finish → Frontend and verification
```

- T003 needs T002; T004 needs T003; T006 needs T005; T007 needs T003 and T004.
- US2 and US3 both need US1. They do not need each other, but both add to `tests/Feature/Finance`.
- T024 needs T023; T025 is last.

### Parallel opportunities

- T006 with T007; T008 with T009; T017 with T018; T020 with T021 and T022.
- Test files can be written together. Test **runs** share databases, so one at a time unless each has its own.

```text
# US1 tests together:
T008 tests/Feature/Finance/ReservationPaymentTest.php
T009 tests/Feature/Finance/SaleConcurrencyTest.php
```

## Implementation Strategy

**Smallest useful version**: Phases 1 to 3 record payments. **First version worth showing**: add Phase 4, so staff see the balance. Then US3, the finish and the screens.

Sales stay switched off unless `FEATURE_SALES` is set, so stopping after any checkpoint is safe. Commit only when the owner asks.
