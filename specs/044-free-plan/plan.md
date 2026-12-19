# Implementation Plan: Free Plan After the Trial

**Branch**: `044-free-plan` | **Date**: 2026-12-19 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/044-free-plan/spec.md`

## Summary

When a trial ends unpaid, or a cancelled paid plan reaches its period end, the account moves to
a new `free` subscription state on the plan marked as the free fallback, instead of `expired`.
A Free account keeps writing, renews monthly with no order, and gets the plan's monthly credits
through the existing period-started grant. Plan versions gain `ai_features`, `max_hotels` and
`max_rooms`, copied into the subscription's terms. One check in `AiCostContext::for()` refuses an
agent the plan does not include (`FeatureNotInPlanException`, `402 not_in_plan`); pitching and
proactive messages are gated where they already decide. A `PlanLimits` service (replacing
`TrialLimits`) enforces hotel and room limits on every path that adds one, and the trial carries
the free plan's limits. See [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Sanctum, database queue, Laravel Notifications, `laravel/ai` (unchanged), Pest 4. Nothing new to install.

**Storage**: PostgreSQL. One migration: `plans.is_free_fallback` (+ partial unique index),
`plan_versions.ai_features|max_hotels|max_rooms`, `subscriptions.trial_room_limit`. See [data-model.md](data-model.md).

**Testing**: Pest feature tests on real Postgres in `tests/Feature/Billing/`, plus `AiPlatform/`,
`Concierge/`, `Recommendations/`, `Rooms/`, `Core/`, `ImportExport/`, `Superadmin/` and the
invariants ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server. No new job or lane: `AdvanceSubscriptionsJob` does the moves.

**Project Type**: JSON API web service

**Performance Goals**: The plan check in `AiCostContext` reads the subscription row already read
for the read-only check (one query, not two). Limit checks are one count under the account lock
already taken for hotels.

**Constraints**: No shipped migration edited. No backfill (no production data). Only
`CreditLedger` writes credit tables; only `BillingStanding` moves grace/suspension (untouched).
`CreditsNeverBlockTest` and `SubscriptionRouteInventoryTest` must pass unchanged.

**Scale/Scope**: 1 migration, 1 new state, 2 new enums (`AiFeature`) + 3 extended, 1 exception,
1 service (`PlanLimits`, replaces `TrialLimits`), ~12 changed files (Subscriptions, Orders,
PlanCatalogue, AdvanceSubscriptionsJob, AiCostContext, credit listener, SubscriptionController,
AiAdvisorController, insights/recommendation controllers, PitchEligibilityService,
EvaluateProactiveTriggersJob, room-creating paths). No new route.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Free keeps every operational write; only AI and growth are limited |
| II. Preserve and Evolve | Pass | Reuses the period/credit grant path, `AiCostContext`, `PlanChanges`, `cancel()`, `TrialLimits` (generalised), `StaffNotices`, plan versions and `migrateSubscribers` |
| III. Tenant Isolation | Pass | Subscription is account-level; limits count the account's own hotels/rooms under its lock. Job runs per subscription as today |
| IV. Permission-Based Authorization | Pass | Billing stays owner/admin-only outside the enum. No new permission. No super-admin bypass in hotel policies |
| V. AI through tools | Pass | Refusal happens before any agent runs; `CreateRoomTool` calls the same limit check |
| VI. Auditability | Pass | `billing.moved_to_free` platform event with cause; refusals recorded on the AI run (`not_in_plan`) |
| VII. Data integrity and idempotency | Pass | Moves run under the subscription row lock; Free periods grant via the existing `period:{id}` key; no orders for Free |
| VIII. Tested at the boundary | Pass | Feature tests per story, isolation for limits, invariants unchanged |
| IX. Spec-driven delivery | Pass | Spec 044, Phase 15 billing |
| MVP Boundary | Pass | Platform billing only; never touches the guest transaction ledger |
| Internationalization | Pass | New notice and refusal texts in `lang/en` and `lang/ar` |
| API Design: breaking changes documented | Pass | New `free` state, `not_in_plan`, `plan_limit` reasons → `docs/latest-changes-2026-12-19.md` |
| Rule 22: new architecture justified | Pass | No new table; one new state because Free differs from `active` in four rules (no orders, not paying, first-payment path, auto-follows the current Free version) |

**Gate result**: Pass. Re-checked after Phase 1: unchanged.

## Project Structure

### Documentation (this feature)

```text
specs/044-free-plan/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── tenant-api.md
│   └── superadmin-api.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
app/
├── Enums/AiFeature.php                       # new
├── Enums/SubscriptionState.php               # + FREE
├── Enums/BillingNoticeKind.php               # + MOVED_TO_FREE
├── Enums/PitchGate.php                       # + NOT_IN_PLAN
├── Exceptions/FeatureNotInPlanException.php  # new, extends AiRefusedException
├── Models/{Plan,PlanVersion,Subscription}.php
├── Services/Billing/
│   ├── PlanLimits.php                        # new, replaces TrialLimits
│   ├── PlanCatalogue.php                     # fields, snapshot, free fallback
│   ├── Subscriptions.php                     # moveToFree(), Free renewals, activate from Free
│   └── Orders.php                            # no order for Free periods
├── Jobs/Billing/AdvanceSubscriptionsJob.php  # trial/cancel end → moveToFree()
├── Jobs/EvaluateProactiveTriggersJob.php     # skip plans without proactive
├── Listeners/Billing/GrantCreditsFromBilling.php
├── Services/Pitching/PitchEligibilityService.php
├── Support/Ai/AiCostContext.php
├── Http/Controllers/Billing/SubscriptionController.php
├── Http/Controllers/AiPlatform/{AiAdvisorController,AiInsightsController}.php
├── Http/Controllers/Recommendations/RecommendationController.php
├── Http/Controllers/Rooms/RoomController.php, Ai/Tools/CreateRoomTool.php,
│   Services/HotelSetupService.php, Support/Import/Reservations/ReservationImportWriter.php,
│   Services/Superadmin/HotelAdministration.php   # limit checks
└── Http/Requests|Resources (Billing, Superadmin/Billing)
database/migrations/2026_12_19_000001_add_free_plan_terms.php
database/seeders/BillingSeeder.php            # + free plan
lang/{en,ar}/billing.php, notifications texts
tests/Feature/Billing/FreePlan*Test.php, PlanLimitsTest.php, …
docs/subscriptions-, superadmin-billing-, credits-, notifications-api-documentation.md,
docs/latest-changes-2026-12-19.md
```

**Structure Decision**: Existing Laravel layout; billing logic stays in `app/Services/Billing`.

## Complexity Tracking

No violations.
