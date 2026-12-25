# Implementation Plan: Simple Sales

**Branch**: `049-simple-sales` | **Date**: 2026-12-25 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/049-simple-sales/spec.md`

## Summary

One new table, `sales`, replaces `transactions`. One service, `SaleService`, is its only writer: add,
pay a booking, import, void. A booking is Paid when it has a sale that is not voided, enforced by a
partial unique index. Totals come from the same filtered query as the list. The old ledger's code,
table and permissions are removed, and the platform switch is renamed. Decisions are in
[research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13; frontend TypeScript, Next.js 16

**Primary Dependencies**: `maatwebsite/excel` 3.1, Sanctum, Pest 4; Zustand and zod. Nothing new to install.

**Storage**: PostgreSQL. One migration: drops `transactions`, creates `sales` ([data-model.md](data-model.md)).

**Testing**: Pest on real Postgres, including two-connection tests; Playwright for the frontend ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server, 2 GB. No new job, lane, worker or scheduled task.

**Project Type**: JSON API web service plus the separate frontend in `D:\ecosystem-frontend`.

**Performance Goals**: a 5,000-row import in under one minute, in one request, with a fixed number of lookup queries. The booking list gains one subquery, none per row.

**Constraints**: at most one active sale per booking, also under concurrent requests. Import is all or nothing. Nothing visible while the switch is off. No shipped migration edited.

**Scale/Scope**: 1 migration, 1 model, 2 enums, 1 service, 4 support classes, 1 controller, 9 endpoints, 3 permissions. Removes 1 model, 1 enum, 2 services, 1 import, 3 permissions and 4 endpoints.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

Checked against v3.1.0.

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Sales are structured rows; no AI involved |
| II. Preserve and Evolve | Justified | Replaces the ledger instead of isolating it. See Complexity Tracking |
| III. Tenant Isolation | Pass | `BelongsToHotel`; submitted stay and booking ids are checked against the hotel; isolation tests |
| IV. Permission-Based Authorization | Pass | `sales.view`, `sales.add`, `sales.void`; paying a booking also needs `bookings.view`. Each tested with and without |
| V. AI through tools | Pass | No AI tool reads or writes sales |
| VI. Auditability | Pass | Sale created and voided are audited; an import writes one summary event |
| VII. Integrity and idempotency | Pass | Unique indexes on active booking sale and on receipt number; import runs in one database transaction |
| VIII. Tested at the boundary | Pass | Service, API and concurrency tests on Postgres |
| IX. Spec-driven delivery | Pass | Spec 049 |
| MVP Boundary, rules 19 and 20 | Pass while off | Records money received, never collects it. No MVP feature depends on it. The spec deprecates the ledger explicitly. **Turning it on needs the owner's approval and a constitution amendment** ([R11](research.md#r11-governance)) |
| Import and Migration | Pass | Idempotent by receipt number; every wrong row reported |
| API Design: breaking changes documented | Pass | Old endpoints and fields listed in [contracts/sales-api.md](contracts/sales-api.md#removed); latest-changes document |

**Gate result**: Pass, with one justified deviation. Re-checked after Phase 1: unchanged.

## Project Structure

### Documentation (this feature)

```text
specs/049-simple-sales/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/sales-api.md
├── checklists/requirements.md
└── tasks.md                 # /speckit-tasks
```

### Source Code

```text
app/
├── Enums/                   SaleCategory, SaleSource (new); Permission, MeterFeature (changed)
├── Models/Sale.php          (new); Booking gains activeSale()
├── Services/Sales/SaleService.php             (new) the only writer
├── Support/Sales/           (new)
│   ├── SaleQuery.php        the one filtered query for list and totals
│   ├── SaleImportFile.php   reads and checks the template
│   └── SaleImportTemplate.php
├── Support/Stays/RoomOccupancy.php           (new) who was in a room at a moment
├── Support/Import/AmountParser.php            (new) moved out of RowNormalizer, shared
├── Http/Controllers/Finance/SaleController.php
├── Http/Requests/           SaleIndexRequest, StoreSaleRequest, PayBookingRequest, VoidSaleRequest, ImportSalesRequest
├── Http/Resources/SaleResource.php; BookingResource (changed)
├── Policies/SalePolicy.php
└── Services/Reports/ConversionReport.php      (changed)
database/migrations/2026_12_25_000001_replace_transactions_with_sales.php
routes/api.php, config/features.php, .env.example
tests/Feature/Finance/       SaleControllerTest, SalePaymentTest, SaleSummaryTest, SaleVoidTest, SaleImportTest, SaleConcurrencyTest, SaleModelTest, SalesFeatureFlagTest
docs/sales-api-documentation.md                (replaces transaction-api-documentation.md)

D:\ecosystem-frontend
├── app/sales/page.tsx       (replaces app/transactions)
└── src/                     components/sales, services, store, types, schemas, hook; BookingModal, navigation, role editor
```

**Structure Decision**: The existing layered layout and the `Finance/` module folder. The frontend
follows from a handoff document, as in earlier specs.

## Delivery Order

Each step leaves the application working and the switch off.

1. **Replace the ledger**: migration, model, permissions, switch, removal of old code and tests, conversion report.
2. **P1**: add and list a sale, pay a booking, totals.
3. **P2**: void, import.
4. **Docs and frontend**: API docs, latest changes, handoff, screens.
5. **Owner tries it**, then decides on switching it on.

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
| --- | --- | --- |
| Deleting the isolated ledger (Principle II, MVP Boundary "preserved but isolated") | The owner asked for a redesign because the ledger is too complex. It has no production data and has never been switched on | Keeping both leaves two answers to "what did guests buy?". Changing it in place keeps the append-only and evidence rules that cause the complexity |
