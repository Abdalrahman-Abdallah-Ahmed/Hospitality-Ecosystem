# Implementation Plan: Plans, Subscriptions & Trial

**Branch**: `034-plans-subscriptions-trial` | **Date**: 2026-12-01 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/034-plans-subscriptions-trial/spec.md`

## Summary

Give every account one subscription: a 14-day trial at birth, a plan chosen by the owner that
starts once its first amount is paid, monthly periods anchored to the activation moment,
upgrades now and downgrades at renewal, cancellation to period end, and read-only with no AI
once it expires. A super-admin catalogue holds versioned plans (room-count bands with a fee per
hotel, included credits, a credit-rate set), top-up packs and exchange rates. Each period,
upgrade or added hotel produces an immutable order in EGP, net plus 14 % VAT, which the
payments spec (SPEC-112) will collect; until then a super admin marks it paid. Margin reports
read that revenue instead of the hand-filled contract value, which is dropped.

The approach reuses the existing choke points: an account hook starts the trial (R1), one
tenant middleware makes an expired account read-only (R2), and the one AI entry point
(`AiCostContext::for()`) refuses AI for it (R3). Credits are not granted here; events hand the
figures to SPEC-111 (R9). See [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Sanctum, the database queue, Laravel Notifications (mail), `brick/math`
(already installed). Pest 4. Nothing new.

**Storage**: PostgreSQL. Nine new tables, one column dropped from `hotel_groups`. See
[data-model.md](data-model.md).

**Testing**: Pest feature tests on real Postgres, new module folder `tests/Feature/Billing/`,
plus `Superadmin/`, `AiPlatform/`, `Concierge/` and the invariants.

**Target Platform**: Linux server. One new scheduled job on the existing `default` lane; no new
worker.

**Project Type**: JSON API web service

**Performance Goals**: One indexed read of the account's subscription per non-GET hotel request
and per outermost AI run, memoised for the request or job. Lifecycle job handles every due
subscription in well under its 15-minute interval at the expected few hundred accounts.

**Constraints**: No payment provider. No credit ledger. No shipped migration edited. No backfill
or rollback design (no production data). `TenantContext`, `ResolveTenant` and `User` don't
change. Money in integer minor units.

**Scale/Scope**: ~23 new routes (8 tenant, ~15 super admin), 10 migrations, ~12 models, 5
services, 1 middleware, 1 job, 1 policy, 1 notification, 5 events, 3 exceptions, 5 enums.
6 existing files change for the AI refusal, 3 for margin, 3 for the account resource.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Billing data is structured domain data; nothing operational is changed or removed. Read-only blocks writes, never deletes |
| II. Preserve and Evolve | Pass | Reuses `AiCostContext`, `AiRun::refused`, `UNAVAILABLE_REPLY`, `EventLogger::recordPlatform`, `GenericQuery`, the tenant middleware stack and seat metering. The hand-filled `contract_value_monthly` is replaced on purpose, as its own migration comment planned |
| III. Tenant Isolation | Pass | Billing is account-level; every tenant read goes through the caller's account, and another account's ids are `404`. Lifecycle job is `cross_hotel` with a reason, reading rooms with the hotel scope removed explicitly. Isolation test added |
| IV. Permission-Based Authorization | Pass | Billing is admin-only and outside the enum, like users, staff roles and hotel settings (CLAUDE.md item 4), because it is account-level and money-bearing. View = admin of the account, change = owner. Super admins act only through `/api/superadmin`; an impersonating super admin is refused on change routes (`not_impersonating`) |
| V. AI through tools | Pass | No tool changes. The refusal is at the AI entry point, before any agent runs |
| VI. Auditability | Pass | Every subscription and catalogue change writes one event with its actor (owner, super admin or system). Orders are immutable; corrections are new rows |
| VII. Data integrity and idempotency | Pass | Transitions lock the subscription row in a transaction. Periods unique on `(subscription_id, starts_at)`, amounts unique on `idempotency_key`, `confirmPaid()` refuses a second payment |
| VIII. Tested at the boundary | Pass | Feature tests per story, isolation, authorization, route and job inventories ([quickstart.md](quickstart.md)) |
| IX. Spec-driven delivery | Pass | Master plan v1.1 Phase 15, SPEC-110 |
| MVP Boundary / rule 19 | Pass | Rule 19 and the MVP Boundary cover guest-side payments and settlement (constitution v3.0.1). This spec collects no payment and never writes to the guest transaction ledger |
| Internationalization | **Justified deviation** | New API messages and the trial mail are English only. See [Complexity Tracking](#complexity-tracking) |
| Security: least privilege | Pass | Hotels never see credit rates, cost or exchange rates. Subscription columns are not mass-assignable from requests |
| API Design: breaking changes documented | Pass | `402` on writes for a read-only account, and the `contract_value_monthly` / margin shape change, go in `docs/latest-changes-2026-12-01.md` |
| Rule 22: new architecture justified | Pass | New tables only where nothing holds the concept; enforcement reuses existing choke points ([research.md](research.md)) |

**Gate result**: Pass, with one justified deviation.

**Post-design re-check**: Pass, no change. The design added no new access path: the only new
tenant routes are account-level and owner/admin-gated, and the super-admin routes sit in the
guarded file.

## Project Structure

### Documentation (this feature)

```text
specs/034-plans-subscriptions-trial/
├── spec.md
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── subscription-api.md
│   └── superadmin-billing-api.md
├── checklists/
│   └── requirements.md
└── tasks.md             # /speckit-tasks, not created here
```

### Source Code (repository root)

```text
app/
├── Enums/
│   ├── SubscriptionState.php                         # new, readOnly(), aiAllowed()
│   ├── PlanStatus.php, OrderKind.php             # new
│   ├── BillingInterval.php                           # new (month)
│   └── MeterFeature.php                              # ROOMS seat
├── Events/Billing/                                   # new: TrialStarted, SubscriptionActivated,
│                                                     #   SubscriptionPeriodStarted, SubscriptionUpgraded, SubscriptionExpired
├── Exceptions/
│   ├── AiRefusedException.php                        # new abstract parent (R3)
│   ├── AiSpendCeilingExceededException.php           # extends AiRefusedException
│   └── SubscriptionInactiveException.php             # new
├── Http/
│   ├── Controllers/
│   │   ├── Billing/SubscriptionController.php        # new: show, plans, choose, cancel, resume, scheduled-change
│   │   ├── Billing/OrderController.php           # new: index, show
│   │   ├── AiPlatform/AiAdvisorController.php        # catch AiRefusedException
│   │   └── Superadmin/
│   │       ├── PlanController.php, PlanVersionController.php,
│   │       ├── CreditRateSetController.php, TopupPackController.php,
│   │       ├── ExchangeRateController.php, AccountSubscriptionController.php,
│   │       ├── OrderController.php               # new
│   │       ├── AccountController.php                 # filters, no contract value
│   │       └── AiCostController.php                  # margin from SubscriptionRevenue
│   ├── Middleware/EnsureSubscriptionActive.php       # new, alias subscription_active
│   ├── Requests/Billing/…, Requests/Superadmin/Billing/…   # new
│   └── Resources/Billing/…, Resources/Superadmin/Billing/… # new; AccountResource gains subscription
├── Jobs/
│   ├── Billing/AdvanceSubscriptionsJob.php           # new, default lane, cross_hotel
│   ├── AiCost/FlagAiCostOverrunsJob.php              # revenue from SubscriptionRevenue
│   ├── ExtractGuestMemoriesJob.php, IndexKnowledgeDocumentJob.php,
│   └── ProcessInboundWhatsAppMessageJob.php          # catch AiRefusedException
├── Models/
│   ├── Plan.php, PlanVersion.php, CreditRateSet.php, TopupPack.php, ExchangeRate.php,
│   ├── Subscription.php, SubscriptionPeriod.php, Order.php, OrderLine.php   # new
│   ├── HotelGroup.php                                # created hook, subscription(), drop contract value
│   └── Room.php                                      # seat recount hooks
├── Notifications/TrialEndingNotification.php         # new, queued mail to the owner
├── Policies/SubscriptionPolicy.php                   # new
├── Services/
│   ├── Billing/
│   │   ├── Subscriptions.php                         # startTrial, choose, cancel, resume, expire, renew
│   │   ├── PlanChanges.php                           # compare, upgrade, schedule
│   │   ├── Orders.php                            # build lines, proration, VAT, void
│   │   ├── SubscriptionPayments.php                  # confirmPaid (SPEC-112 calls it too)
│   │   ├── TrialLimits.php                           # assertCanAddHotel
│   │   ├── SubscriptionRevenue.php                   # margin revenue, apportioned, USD
│   │   └── PlanCatalogue.php                         # versioning, publish, retire, migrate
│   ├── Metering/MeteringService.php                  # ROOMS in recountSeats
│   └── Superadmin/HotelAdministration.php            # TrialLimits check
├── Support/Ai/AiCostContext.php                      # subscription check before the ceiling
└── Support/Billing/SubscriptionRefusal.php           # 402 / 409 response builder
config/billing.php                                    # new
database/migrations/2026_12_01_00000{1..9}_*.php, 2026_12_01_000010_drop_contract_value_from_hotel_groups.php
database/seeders/DatabaseSeeder.php                   # startTrial for seeded accounts; sample EGP plans for dev
lang/en/billing.php                                   # new
routes/api.php                                        # subscription_active on the group, 8 routes, opt-outs
routes/superadmin.php                                 # billing routes
routes/console.php                                    # AdvanceSubscriptionsJob every 15 min
bootstrap/app.php                                     # alias, priority before SubstituteBindings
tests/
├── Feature/Billing/                                  # new module folder (see quickstart)
├── Feature/Invariants/SubscriptionRouteInventoryTest.php    # new
├── Feature/Invariants/TenantIsolationTest.php        # subscription + order
├── Feature/AiPlatform/AiCostAttributionTest.php      # margin cases
├── Feature/Superadmin/AccountAdministrationTest.php  # contract value removed, filters
└── Inventory/entry_points.php                        # routes and the job
```

**Structure Decision**: The existing Laravel layers, with a new `Billing` module: controllers in
`app/Http/Controllers/Billing/`, services in `app/Services/Billing/`, tests in
`tests/Feature/Billing/`. The module is added to the CLAUDE.md module table. Super-admin
endpoints stay in `Superadmin/` beside the other account administration.

## Design Notes

- **One owner of state**: only `Subscriptions`, `PlanChanges` and `SubscriptionPayments` write
  `subscriptions`; the model's state columns are not fillable, as suspension's aren't.
- **Snapshot, never live**: amounts and periods read `subscription.terms`, never the catalogue.
  The catalogue is read only when a choice, migration or scheduled change is applied.
- **Expiry is enforced at two points only**: `subscription_active` (writes) and
  `AiCostContext::for()` (AI). Scheduled non-AI jobs keep running (spec assumption).
- **Pluggable payment**: `SubscriptionPayments::confirmPaid()` is the only way an amount becomes
  paid and the only trigger of activation from a pending choice (R4).
- **SPEC-111 seam**: events plus `subscription_periods.included_credits` (R9); SPEC-111's
  "credits exhausted" becomes a third `AiRefusedException` child (R3).

## Corrections to the spec

Found while planning, from the code.

| Spec | This plan | Source |
| --- | --- | --- |
| US1-5/6: "the owner adds a second hotel" | Owners cannot add hotels today; the limit is enforced in the super-admin hotel creation path, and any future tenant path calls the same check | [R10](research.md#r10-the-trial-hotel-limit) |
| US8 margin "for the matching period" | Revenue apportioned by time over the requested range, so the whole-calendar-month restriction is dropped | [R12](research.md#r12-margin-without-the-hand-filled-value) |
| FR-015 "every create, update and delete … refused" | Voucher generation (a `POST` that renders saved data) stays allowed, listed in the route inventory | [R2](research.md#r2-read-only-for-an-expired-account) |

## As built (2026-12-01)

Where the implementation differs from the structure above, simpler and with the same behaviour:

| Plan | Built |
| --- | --- |
| `SubscriptionActivated` event | Dropped: activation is `SubscriptionPeriodStarted` with `activation: true` |
| `Support/Billing/SubscriptionRefusal` | Not needed: the middleware returns the `402` itself; `BillingRuleException` carries `body.reason` for `409 custom_terms` and `422 trial_hotel_limit` |
| Five catalogue controllers | `Superadmin\PlanController` (plans and versions) and `Superadmin\BillingCatalogueController` (rate sets, top-up packs, exchange rates) |
| Owner actions audited with `EventLogger::record()` | Every billing change is one `billing.*` platform event (`recordPlatform`), with the signed-in owner or super admin as actor, or the system |
| Custom terms with `apply: now \| renewal` | One behaviour: custom terms apply to every order made from then on; orders already made keep their amounts |
| Frozen rows guarded per model | One trait, `App\Models\Concerns\Freezable` |
| `MeteringService` seats | `MeterFeature::ROOMS` added; `Room` recounts on create, delete and move |
| Revenue in USD | Assumes a two-decimal currency (EGP, USD) when converting minor units |

## Documentation

- **Create**: `docs/subscriptions-api-documentation.md` (tenant routes),
  `docs/superadmin-billing-api-documentation.md`, `docs/latest-changes-2026-12-01.md` (the
  `402` every client must handle; margin shape; `contract_value_monthly` removed).
- **Modify**: `docs/ai-cost-attribution-api-documentation.md` (margin),
  `docs/superadmin-accounts-api-documentation.md` (filters, subscription summary, contract value
  removed), `docs/auth-api-documentation.md` (registration starts a trial),
  `docs/staff-roles-api-documentation.md` (billing is admin-only, not a grantable permission).
- **Modify**: `CLAUDE.md` (request flow gains `subscription_active`; `Billing/` module row;
  `402` opt-out rule for new routes).
- Frontend changes follow from a changes document after implementation.

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| New API messages and the trial-ending mail are English only (Internationalization) | Nothing in `app/` sets a request locale, so no API message can be served in Arabic today (same finding as spec 024). The client can translate from `body.reason` and `body.state`. The guest-facing reply reuses the existing text | Adding request-language selection for these messages is a platform change outside this spec |
