# Implementation Plan: Plans as Bundles

**Branch**: `045-plan-bundles` | **Date**: 2026-12-21 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/045-plan-bundles/spec.md`

## Summary

A plan version gets one monthly `price_minor` for the whole account in place of room-count bands,
and its room limit becomes `max_rooms_per_hotel`. Orders carry one plan line, adding a hotel costs
nothing, and an upgrade is simply a higher price. `PlanLimits` stays the single check and now
counts each hotel on its own and names the one that is over. A scheduled plan is checked again when
it applies: one that no longer fits is dropped, and the owner is told why. Most of the work is
removal. See [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Sanctum, database queue, Laravel Notifications, Pest 4. Nothing new to install.

**Storage**: PostgreSQL. One migration on `plan_versions` and `order_lines` that also converts the copied terms in `subscriptions` and `subscription_periods` ([data-model.md](data-model.md)). It runs unattended in the deploy workflow, so it must succeed on a database with data.

**Testing**: Pest on real Postgres, mostly `tests/Feature/Billing/`, then `Superadmin/`, `Rooms/`, `ImportExport/`, `Core/`, `AiPlatform/` and the invariants ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server. No new job, lane or route.

**Project Type**: JSON API web service

**Performance Goals**: Adding a room counts one hotel. Checking a whole account is one grouped query, not one per hotel.

**Constraints**: No shipped migration edited. Only `CreditLedger` writes credit tables, and only `BillingStanding` moves grace and suspension. `CreditsNeverBlockTest`, `SubscriptionRouteInventoryTest` and `CostVisibilityTest` keep their assertions.

**Scale/Scope**: 1 migration, about 20 changed files in `app/`, 2 new notice kinds, about 25 test files touched (most only through the shared `blPlan()` helper), 6 docs.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Only adding rooms or hotels past a limit is refused; existing rooms stay usable (FR-009) |
| II. Preserve and Evolve | Pass | Extends `PlanLimits`, `PlanChanges`, `Subscriptions`, `BillingStandingNotification`. Bands and the added-hotel charge go because the spec replaces them; existing rows are converted, not deleted |
| III. Tenant Isolation | Pass | Counts are per account and per hotel. A hotel is named only to someone who can reach it, in refusals and in each recipient's notice ([R9](research.md#r9-notices-that-name-the-limit)). Isolation tests included |
| IV. Permission-Based Authorization | Pass | No new operation or permission. Billing stays outside the enum |
| V. AI through tools | Pass | `CreateRoomTool` keeps the same check |
| VI. Auditability | Pass | A dropped change and a skipped migration are recorded with the limit |
| VII. Data integrity | Pass | The account row lock covers count and insert; period changes run under the subscription lock; order keys unchanged |
| VIII. Tested at the boundary | Pass | A test per scenario in [quickstart.md](quickstart.md) |
| IX. Spec-driven delivery | Pass | Spec 045, clarified 2026-12-21 |
| MVP Boundary | Pass | Platform billing only |
| Internationalization | Pass | New texts in `lang/en` and `lang/ar` |
| API Design: breaking changes documented | Pass | `docs/latest-changes-2026-12-21.md`, then the frontend handoff |

**Gate result**: Pass. Re-checked after Phase 1: unchanged.

## Project Structure

### Documentation (this feature)

```text
specs/045-plan-bundles/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/{tenant-api,superadmin-api}.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
database/migrations/2026_12_21_000001_reshape_plans_as_bundles.php   # new
database/seeders/BillingSeeder.php                    # four bundles
app/Models/{PlanVersion,Subscription,OrderLine}.php
app/Enums/{OrderKind,BillingNoticeKind}.php          # OrderKind: comment only
app/Notifications/BillingStandingNotification.php     # body names the limit
app/Services/Billing/
├── PlanCatalogue.php      # price, snapshot, zero-price rule
├── PlanLimits.php         # per hotel, names the hotel
├── Orders.php             # one plan line; no forHotelAdded/costsMore
├── PlanChanges.php        # upgrade = higher price
└── Subscriptions.php      # fit check on apply, notices, custom terms, no hotelJoined
app/Services/Superadmin/HotelAdministration.php
app/Support/Import/Reservations/ReservationImportWriter.php   # message only
app/Http/Controllers/Superadmin/{PlanController,AccountSubscriptionController}.php
app/Http/Requests/Superadmin/Billing/{PlanVersionRequest,SubscriptionChangeRequest}.php
app/Http/Resources/Billing/{PlanResource,SubscriptionResource,OrderResource}.php
config/billing.php                                    # comment only
lang/{en,ar}/billing.php
tests/Pest.php, tests/Feature/…
docs/{subscriptions,superadmin-billing,payments,notifications,ai-cost-attribution}-api-documentation.md
docs/latest-changes-2026-12-21.md
```

**Structure Decision**: Existing Laravel layout; billing logic stays in `app/Services/Billing`.

## Complexity Tracking

No violations.
