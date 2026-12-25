---

description: "Task list for hotel currencies"
---

# Tasks: Hotel Currencies

**Input**: [plan.md](plan.md), [spec.md](spec.md), [research.md](research.md), [data-model.md](data-model.md), [contracts/hotel-currencies-api.md](contracts/hotel-currencies-api.md), [quickstart.md](quickstart.md)

**Tests**: Required (constitution VIII). Write a story's tests first and see them fail.

Rules for every task: never add amounts of different currencies; a record's own currency is always accepted; only the writers check the hotel's list (R3); never edit a shipped migration or weaken an invariant test; never edit `D:\ecosystem-frontend`; `FEATURE_SALES` stays off by default.

## Phase 1: Setup

- [X] T001 Confirm the branch is `052-hotel-currencies` and start Postgres with `docker compose -f .postgres/compose.yaml up -d`

## Phase 2: Foundational (blocks every story)

- [X] T002 [P] Create `app/Support/Money/Currencies.php`: a constant list of active ISO 4217 alphabetic codes (include EGP, USD, EUR, GBP, SAR, AED and every code in `app/Support/Billing/Money::minorUnits()`), `codes(): array`, `has(string $code): bool` (upper case), and `message(string $code): string` returning "{CODE} is not one of this hotel's currencies. Add it in Settings."
- [X] T003 [P] Create `database/migrations/2026_12_27_000001_add_hotel_currencies.php`: `hotels.accepted_currencies` json not null default `[]`; `sales.covered_amount` decimal(12,2) null and `sales.covered_currency` string(3) null; checks `(reservation_id IS NULL) = (covered_amount IS NULL)`, `(reservation_id IS NULL) = (covered_currency IS NULL)`, `covered_amount > 0`; `down()` removes them. No backfill
- [X] T004 In `app/Models/Hotel.php`: fillable and `array` cast for `accepted_currencies`, `currencies(): array` (hotel currency first, then the others, unique) and `acceptsCurrency(string $code): bool`. In `app/Models/Sale.php`: add both covered columns to fillable, casts (`decimal:2`) and `eventLoggedAttributes()`. Because T003 requires the covered pair on every reservation payment, also do here: `SaleService::payReservation()` sets `covered_amount` = amount and `covered_currency` = the reservation's currency, `Reservation::loadPaidAmount()` and `scopeWithBalance()` sum `covered_amount` instead of `amount`, and `makeSale()` in `tests/Pest.php` sets both (= amount and currency) when `reservation_id` is given; `tests/Feature/Finance` must pass before US1 starts; run `php artisan migrate:fresh` on the dev database only after the owner agrees

## Phase 3: User Story 1 - Set the hotel's currencies once (P1) MVP

**Independent Test**: Set EGP plus USD, then create an activity, booking, reservation and sale and check each currency.

- [X] T005 [P] [US1] Create `tests/Feature/Core/HotelCurrenciesTest.php`: settings save and dedupe `accepted_currencies` and drop the hotel currency; a made-up code is `422` for `currency`, `accepted_currencies` and account `default_currency`; only the general-settings permission may change them; another hotel unaffected; `currencies` on both hotel bodies; `PATCH /api/hotel/{id}` with `accepted_currencies` is `422`; a change is in the event log; `GET /api/currencies` needs only the API key
- [X] T006 [P] [US1] In `tests/Feature/Reservations/`, `Activities/`, `Finance/` and `ImportExport/` add: a reservation without a currency gets the hotel's; GBP is refused on reservation create and update, `POST /api/sales`, both imports and `CreateReservationTool`; a record's own removed currency can be edited and paid; `currency` on activity create/update and booking create is `422`; re-pricing an activity gives it the hotel currency; `POST /api/booking/{id}/pay` with another `currency` still records the booking's. Update the tests that send a currency to activities or bookings (`Activities/ActivityControllerTest.php`, `Activities/BookingValueTest.php` around line 153)
- [X] T007 [US1] In `app/Support/Settings/SettingsCatalog.php` add the hotel-level, column-backed `accepted_currencies` field (array of distinct codes from `Currencies`, default `[]`) and restrict `currency` and `default_currency` to the list; drop the hotel currency from the array on save (in `app/Services/Settings/SettingsWriter.php` through a `general` section handler). In `app/Http/Controllers/Core/HotelController.php` add `'accepted_currencies' => SettingsSection::GENERAL` to `MOVED_TO_SETTINGS`, so `PATCH /api/hotel/{id}` cannot write it unchecked. Use the same rule in `RegisterUserRequest` and `Superadmin/{StoreAccountRequest,StoreHotelRequest,UpdateAccountRequest}`
- [X] T008 [US1] Add `currencies` to `app/Http/Resources/HotelResource.php` and `HotelSummaryResource.php`; create `app/Http/Controllers/Core/CurrencyController.php` and route `GET /currencies` in the `api.key` group of `routes/api.php`
- [X] T009 [US1] In `app/Support/Reservations/ReservationCreator.php`: a new reservation without a currency gets the hotel's; `create()` and `update()` refuse on `currency` one that is not accepted and differs from the record's. Report the same as a row error in the reservation import (`app/Support/Import/Reservations/`, preview and dry run included)
- [X] T010 [US1] In `app/Services/Sales/SaleService.php` `add()` and `app/Support/Sales/SaleImportFile.php` refuse a currency that is not accepted (a row naming a booking keeps the booking's). Change the template's help text in `app/Support/Sales/SaleImportTemplate.php`
- [X] T011 [US1] Set `'currency' => ['prohibited']` in `StoreActivityRequest`, `UpdateActivityRequest` and `StoreBookingRequest`; in `app/Models/Activity.php` set the hotel currency on create when blank and when `price` changes; remove the typed currency from the staff booking path in `app/Services/BookingService.php` (about line 972)
- [X] T012 [US1] AI tools: remove the currency parameter from `CreateActivityTool`; describe it in `CreateReservationTool` as one of the hotel's currencies; return `currencies` from `GetHotelSettingsTool`

**Checkpoint**: run `Core`, `Reservations`, `Activities`, `Finance`, `ImportExport`, `AiPlatform`.

## Phase 4: User Story 3 - Totals never mix currencies (P1)

**Independent Test**: 100 USD and 5,000 EGP today give two figures.

- [X] T013 [US3] In `tests/Feature/Core/DashboardControllerTest.php`: two currencies give two entries, hotel currency first; one gives one in that currency; none gives `0.00` in the hotel currency; update the existing assertions
- [X] T014 [US3] In `app/Services/Reports/DashboardSummary.php` return `booking_value_today` and `room_revenue_today` as lists of `{currency, amount}` (research R7); pass them through `DashboardController` and `app/Ai/Tools/GetReportTool.php`; check `DashboardCacheTest` and clear any cached old shape by changing the cache key

## Phase 5: User Story 2 - Pay in another currency (P2)

**Depends on** US1.

**Independent Test**: 15,000 EGP covering 300 of 600 USD leaves 300 USD and shows EGP in Sales.

- [X] T015 [US2] In `tests/Feature/Finance/ReservationPaymentTest.php` and `SaleConcurrencyTest.php`: cross-currency stores both pairs; missing `covered_amount` is `422`; `covered_amount` in the same currency is `422`; limit applies to `covered_amount` and names what is left; unaccepted currency refused; the reservation's own removed currency payable; no value means no limit; void restores; Sales totals use `amount`; two concurrent cross-currency payments cannot exceed the value
- [X] T016 [US2] `app/Http/Requests/PayReservationRequest.php` gains `currency` and `covered_amount`; `SaleService::payReservation()` follows data-model.md "Payment" for a second currency (the same-currency case and the sum are done in T004); `SaleResource` gains `covered_amount` and `covered_currency`; `SaleController::payReservation` passes them

## Phase 6: Finish

- [X] T017 [P] Update `docs/` for settings, hotel, activities, bookings, reservations, sales and dashboard; create `docs/latest-changes-2026-12-27.md` with the breaking changes from the contract; document `GET /api/currencies` in `docs/hotel-api-documentation.md` (it is not a tenant route, so `tests/Inventory/` needs no entry unless `EntryPointInventoryTest` names it); add one line to `CLAUDE.md`: `Hotel::currencies()` is the only list, checked in the writers
- [X] T018 Run the `/simplify` skill, then `./vendor/bin/pint` and `composer test`
- [X] T019 Run the `frontend-apply-changes` skill with [frontend-changes.md](frontend-changes.md). Never open a terminal session: send to a running one the owner names, or give them the prompt

**AI evaluation**: T012 and T014 change tool output. The owner decided (2026-12-25) not to run `eval:compare`, which makes paid model calls.

## Dependencies

```text
T001 → T002, T003 → T004 → US1 → US2 → Finish
                        └→ US3 ──────┘
```

US3 needs only Foundational and can be done first: it fixes the live bug.

**Parallel**: T002 with T003; T005 with T006; US3 beside US1. One test run at a time.

**MVP**: Phases 1 to 3, plus Phase 4 for the dashboard fix. Commit only when the owner asks.
