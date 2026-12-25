# Implementation Plan: Reservation Payments

**Branch**: `051-reservation-payments` | **Date**: 2026-12-25 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/051-reservation-payments/spec.md`

## Summary

A reservation payment is a sale with a `reservation_id` and the new category `rooms`. `SaleService`
gains one method, `payReservation()`, which locks the reservation and refuses more than what is left.
The balance is always worked out from the reservation's value and its active sales, never stored.
Everything else (void, list, totals, permissions, switch) is reused from spec 049. Decisions are in
[research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Nothing new to install.

**Storage**: PostgreSQL. One additive migration: a column, an index and two checks on `sales` ([data-model.md](data-model.md)).

**Testing**: Pest on real Postgres, including a two-connection test ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server, 2 GB. No new job, lane or worker.

**Project Type**: JSON API web service. The screens follow through `frontend-changes.md` and the `frontend-apply-changes` skill.

**Performance Goals**: The reservation list gains one subquery, none per row.

**Constraints**: Never paid beyond what is left, also under concurrent requests. Nothing visible while sales are off. No shipped migration edited.

**Scale/Scope**: 1 migration, 1 endpoint, 1 request, 1 small value class, 2 enum cases. No new model, permission or service.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

Checked against v3.1.0.

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Balance comes from reservation and sale rows |
| II. Preserve and Evolve | Pass | Extends `sales`, `SaleService` and `SaleResource`; no second payment table ([R1](research.md#r1-where-a-payment-lives)) |
| III. Tenant Isolation | Pass | `Sale` uses `BelongsToHotel`; the reservation is route-bound in scope; isolation tests |
| IV. Permission-Based Authorization | Pass | `sales.add` and `reservations.view` to pay; `sales.view` for the individual payments; tested with and without |
| V. AI through tools | Pass | No AI tool reads or records payments |
| VI. Auditability | Pass | `sale.created` and `sale.voided`, now with `reservation_id` |
| VII. Integrity and idempotency | Pass | Row lock on the reservation, which every reservation edit already takes; database checks |
| VIII. Tested at the boundary | Pass | Service, API and concurrency tests |
| IX. Spec-driven delivery | Pass | Spec 051 |
| MVP Boundary, rule 19 | Pass while off | Records money received, never collects it. Behind `FEATURE_SALES`. Switching on still needs the owner's approval and the amendment described in spec 049, R11 |
| API Design | Pass | Additive only; no breaking change |

**Gate result**: Pass, no violations. Re-checked after Phase 1: unchanged.

## Project Structure

### Documentation (this feature)

```text
specs/051-reservation-payments/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/reservation-payments-api.md
├── checklists/requirements.md
├── frontend-changes.md      # /speckit-tasks
└── tasks.md                 # /speckit-tasks
```

### Source Code

```text
app/
├── Enums/                   SaleCategory (+ROOMS), SaleSource (+RESERVATION), ReservationPaymentStatus (new)
├── Models/                  Sale (+reservation), Reservation (+payments, paid amount)
├── Support/Sales/ReservationBalance.php       (new) value, paid, left, status
├── Services/Sales/SaleService.php             +payReservation()
├── Support/Reservations/ReservationCreator.php  currency guard under the existing lock
├── Support/Sales/           SaleImportFile, SaleImportTemplate: rooms not offered
├── Http/Requests/           PayReservationRequest (new); StoreSaleRequest: rooms refused
├── Http/Resources/          ReservationResource (+payment, payments), SaleResource (+reservation)
└── Http/Controllers/        Finance/SaleController (+payReservation), Reservations/ReservationController (loads)
database/migrations/2026_12_26_000003_add_reservation_payments_to_sales.php
routes/api.php
tests/Feature/Finance/       ReservationPaymentTest, ReservationBalanceTest (new); SaleModelTest, SaleControllerTest, SaleConcurrencyTest, SaleImportTest, SaleSummaryTest, SalesFeatureFlagTest
docs/                        sales, reservations, staff-roles, latest-changes
```

**Structure Decision**: The existing layout. Payments stay in the `Finance/` module.

## Delivery Order

1. Migration, enums, relations and balance.
2. Record a payment (US1), then show balance and payments (US2; void already exists).
3. Rooms in totals, import and the add form's rules (US3).
4. Docs, `/simplify`, full test run, then the frontend handoff.

## Complexity Tracking

No violations.
