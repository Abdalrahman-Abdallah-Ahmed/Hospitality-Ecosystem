# Implementation Plan: Hotel Currencies

**Branch**: `052-hotel-currencies` (from `051-reservation-payments`) | **Date**: 2026-12-25 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/052-hotel-currencies/spec.md`

## Summary

A hotel keeps `currency` and gains `accepted_currencies`, both set in General settings from a fixed
ISO 4217 list. The few services that write a currency check it against that list; activities and
bookings stop accepting one. A reservation payment records what was received (`amount`, `currency`)
and what it covers (`covered_amount`, `covered_currency`), and the balance sums what it covers. The
dashboard returns one figure per currency. Decisions are in [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Nothing new.

**Storage**: PostgreSQL. One migration ([data-model.md](data-model.md)); the dev database is rebuilt with `migrate:fresh`.

**Testing**: Pest on real Postgres ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server. No new job, lane or worker.

**Project Type**: JSON API. Screens follow through `frontend-changes.md` and the `frontend-apply-changes` skill.

**Performance Goals**: The dashboard keeps two grouped queries; no new query per row anywhere.

**Constraints**: No total mixes currencies. A saved record is never refused for its old currency. Payments stay behind `FEATURE_SALES`; the currency list and dashboard do not.

**Scale/Scope**: 1 migration, 1 read endpoint, 1 code list, 1 setting, no new model or permission.

## Constitution Check

Checked against v3.1.0.

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Totals come from stored rows |
| II. Preserve and Evolve | Pass | Extends the settings module, `SaleService`, `ReservationCreator`, `ReservationBalance` |
| III. Tenant Isolation | Pass | The list is per hotel; each check uses the record's hotel |
| IV. Permission-Based Authorization | Pass | The general-settings permission; no new one |
| V. AI through tools | Pass | AI tools write through the same services, so the same check applies |
| VI. Auditability | Pass | `settings_updated`; sales record both amounts |
| VII. Integrity | Pass | Database checks tie the covered pair to a reservation |
| VIII. Tested at the boundary | Pass | Service and API tests |
| IX. Spec-driven | Pass | Spec 052 |
| MVP Boundary, rule 19 | Pass | Records money only; no conversion or collection |
| API Design | Pass with breaks | Listed in the contract and `latest-changes`; no production clients |

Re-checked after Phase 1: unchanged.

## Project Structure

```text
specs/052-hotel-currencies/   plan.md, research.md, data-model.md, quickstart.md, contracts/

app/
├── Support/Money/Currencies.php          (new) the ISO 4217 codes and the validation rule
├── Support/Settings/SettingsCatalog.php  +accepted_currencies; rules use the list
├── Models/                               Hotel (+currencies()), Activity (sets its currency), Sale
├── Services/Sales/SaleService.php        accepted check; covered amount
├── Services/BookingService.php           no typed currency from staff
├── Services/Reports/DashboardSummary.php per currency
├── Support/Reservations/ReservationCreator.php   default and check
├── Support/Sales/SaleImportFile.php, Support/Import/Reservations/   accepted check per row
├── Ai/Tools/                             CreateActivity, CreateReservation, GetHotelSettings, GetReport
└── Http/                                 requests, resources, CurrencyController (new)
database/migrations/2026_12_27_000001_add_hotel_currencies.php
```

## Delivery Order

1. Code list, column, setting, `Hotel::currencies()` (US1 base).
2. Dashboard per currency (US3): the live bug.
3. Writers: reservations, sales, activities, bookings, imports, AI tools (rest of US1).
4. Cross-currency payment (US2).
5. Docs, `/simplify`, full run, frontend handoff.

## Complexity Tracking

No violations.
