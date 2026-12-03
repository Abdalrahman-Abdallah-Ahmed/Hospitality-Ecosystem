# Implementation Plan: AI Credit Ledger & Enforcement

**Branch**: `035-ai-credit-ledger` | **Date**: 2026-12-02 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/035-ai-credit-ledger/spec.md`

## Summary

Make the credit figures from spec 034 real. Each account gets an append-only ledger of grants
(trial, plan period, upgrade, top-up, per-hotel onboarding, manual) and debits. A debit is
written with every cost-driver meter event, at the subscription's snapshot rates. Plan credits
are spent first, then the other grants, soonest expiry first. A running action may overdraw the
account, and the next grant repays that. At a balance of 0 or below, the one AI entry point
refuses optional AI with a third `AiRefusedException` child. Guests get a fixed reply at most
once a day and an escalation, and non-AI work never stops. Admins get 80 % and 100 % notices by
mail and in a new in-app notification list. Owners buy top-ups as orders that grant credits
once paid. Super admins adjust credits and reconcile meter events, debits and AI usage logs.

The approach reuses the choke points spec 034 prepared: `MeteringService::record()` for debits
(R1), `AiCostContext::for()` for the refusal (R6), the spec 034 events for grants (R13) and
`SubscriptionPayments::confirmPaid()` for top-ups (R12). See [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Sanctum, the database queue, Laravel Notifications (`mail` and
`database` channels), `laravel/ai` (unchanged), Pest 4. Nothing new to install.

**Storage**: PostgreSQL. Five new tables (`credit_grants`, `credit_entries`, `credit_balances`,
`credit_alerts`, `notifications`) and two columns on `orders`. See [data-model.md](data-model.md).

**Testing**: Pest feature tests on real Postgres, mostly in `tests/Feature/Billing/`, plus
`AiPlatform/`, `Concierge/`, `Knowledge/`, `Recommendations/`, `Core/`, `Superadmin/` and the
invariants ([quickstart.md](quickstart.md)).

**Target Platform**: Linux server. One new scheduled job on the existing `default` lane. No new
worker.

**Project Type**: JSON API web service

**Performance Goals**: The 0-credit check is one indexed read per outermost AI run, using the
partial index on spendable grants. A debit is one row lock on `credit_balances`, 1–3 inserts and
one update, inside the meter event's transaction. The guest reply path gets no slower than one
extra indexed read. The expiry job handles every due grant well within its 15-minute interval.

**Constraints**: No payment provider (SPEC-112). No shipped migration edited. No backfill and no
rollback design (no production data). Debits come only from meter events, never from usage logs
or cost. `TenantContext`, `ResolveTenant` and the `Permission` enum don't change.

**Scale/Scope**: About 13 new routes (8 tenant, 5 super admin), 4 migrations, 4 models, 4
services, 1 job, 1 listener, 1 notification, 1 policy, 1 exception, 3 new enums and 3 extended.
About 10 existing files change: the AI entry point, metering, payments, orders, the WhatsApp,
proactive and two knowledge jobs, the advisor controller and `Hotel`.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Credits are structured billing data. Operational work is never blocked by credits (FR-020, enforced by an invariant test) |
| II. Preserve and Evolve | Pass | Reuses `MeteringService`, `AiCostContext`, `AiRun::refused`, `EndWhenAiRefused`, `GuestRequestService::escalate`, the suspended-reply limiter pattern, `SubscriptionPayments`, `Orders`, `Freezable`, `GenericQuery` and Laravel's notification table. The advisor's `503` refusal stays for the existing two reasons |
| III. Tenant Isolation | Pass | The ledger is account-level. Tenant reads go through the caller's account, and per-hotel rows are filtered to `accessibleHotelIds()`. Notifications are per user. The expiry job is `cross_hotel` with a reason. Isolation tests added |
| IV. Permission-Based Authorization | Pass | Credits are admin-only and outside the enum, like billing and usage (CLAUDE.md item 4): money-bearing and account-level. Buying is owner-only (D30). No super-admin bypass in a hotel policy: super-admin actions live in `routes/superadmin.php` |
| V. AI through tools | Pass | No tool changes. The refusal happens before any agent runs |
| VI. Auditability | Pass | The ledger is immutable and records every grant, debit and expiry with its source and actor. Adjustments and top-up purchases also write `billing.credits_*` platform events with their actor (FR-033). Refusals are recorded on the AI run |
| VII. Data integrity and idempotency | Pass | Unique `meter_event_id` per debit, unique grant keys, one expiry per grant, unique alerts. Debits and grants lock the account balance row. `confirmPaid()` stays idempotent per reference |
| VIII. Tested at the boundary | Pass | Feature tests per story, isolation, authorization, never-blocked and route/job inventories ([quickstart.md](quickstart.md)) |
| IX. Spec-driven delivery | Pass | Master plan v1.1 Phase 15, SPEC-111 |
| MVP Boundary / rule 19 | Pass | Platform billing; never writes to the guest transaction ledger |
| Internationalization | **Justified deviation** | The guest-facing fixed reply ships in English and Arabic, chosen from `preferred_language`. Admin-facing API messages, the threshold mail and the in-app notice text are English only. See [Complexity Tracking](#complexity-tracking) |
| Security: least privilege | Pass | Hotels never see rates, cost, USD or exchange rates. A test scans the credit responses (SC-006). Ledger columns are not mass-assignable |
| API Design: breaking changes documented | Pass | The advisor's new `402 credits_exhausted` and the new document failure and skip reasons go in `docs/latest-changes-2026-12-02.md` |
| Notifications | Pass | Queued, after commit, deduplicated by unique alert rows |
| Rule 22: new architecture justified | Pass | New tables only for concepts nothing holds today (ledger, balance, alerts). The notifications table is the framework's own |
| Rule 24: retryable events idempotent | Pass | Every grant source has an idempotency key; debits ride the meter event's key |

**Gate result**: Pass, with one justified deviation.

**Post-design re-check**: Pass, no change. The design added one tenant path that reaches
further than a hotel: the notification routes, which are user-scoped, not hotel-scoped. They
opt out of `hotel_choice` on purpose and read only `$request->user()->notifications()`.

## Project Structure

### Documentation (this feature)

```text
specs/035-ai-credit-ledger/
├── spec.md
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── credits-api.md
│   └── superadmin-credits-api.md
├── checklists/
│   └── requirements.md
└── tasks.md             # /speckit-tasks, not created here
```

### Source Code (repository root)

```text
app/
├── Enums/
│   ├── CreditGrantSource.php, CreditScope.php, CreditEntryKind.php     # new
│   ├── OrderKind.php                                  # + TOPUP
│   ├── KnowledgeDocumentFailure.php                   # + CREDITS_EXHAUSTED
│   ├── ProactiveSkipReason.php                        # + CREDITS_EXHAUSTED
│   └── MeterFeature.php                               # isKnowledgeWork()
├── Exceptions/CreditsExhaustedException.php           # new, extends AiRefusedException
├── Http/
│   ├── Controllers/
│   │   ├── Billing/CreditController.php               # new: show, entries, usage
│   │   ├── Billing/TopupController.php                # new: packs, purchase
│   │   ├── Core/NotificationController.php            # new: index, read, readAll
│   │   ├── AiPlatform/AiAdvisorController.php         # 402 for credits_exhausted
│   │   └── Superadmin/AccountCreditController.php     # new: show, entries, adjust, reconcile, accounts
│   ├── Requests/Billing/…, Requests/Superadmin/Billing/CreditAdjustmentRequest.php
│   └── Resources/Billing/CreditBalanceResource.php, CreditEntryResource.php,
│       CreditUsageResource.php, Resources/Core/NotificationResource.php
├── Jobs/
│   ├── Billing/ExpireCreditGrantsJob.php              # new, default lane, cross_hotel
│   ├── ProcessInboundWhatsAppMessageJob.php           # credits branch: fixed reply + escalation
│   ├── SendProactiveMessageJob.php                    # skip at 0
│   ├── IndexKnowledgeDocumentJob.php, SyncKnowledgeChunksJob.php   # CREDITS_EXHAUSTED failure
├── Listeners/Billing/GrantCreditsFromBilling.php      # TrialStarted, PeriodStarted, Upgraded
├── Models/
│   ├── CreditGrant.php, CreditEntry.php, CreditBalance.php, CreditAlert.php   # new
│   ├── HotelGroup.php                                 # relations
│   ├── Hotel.php                                      # onboarding grant on create; expire on delete/move
│   └── Order.php                                      # topupPack(), topup_terms
├── Notifications/CreditThresholdNotification.php      # new, mail + database, queued
├── Policies/CreditPolicy.php                          # new: view (admin), buyTopup (owner)
├── Services/
│   ├── Billing/
│   │   ├── CreditLedger.php                           # grant*, debitFor, adjust, expire, rebuild
│   │   ├── CreditBalances.php                         # available(), spendableFor(hotel, feature)
│   │   ├── CreditRates.php                            # rates for an account (snapshot / published)
│   │   ├── CreditAlerts.php                           # thresholds after a debit or grant
│   │   ├── CreditReconciliation.php                   # on-request report
│   │   ├── Orders.php                                 # forTopup()
│   │   └── SubscriptionPayments.php                   # TOPUP → grantTopup()
│   └── Metering/MeteringService.php                   # debitFor() in record()'s transaction
└── Support/Ai/AiCostContext.php                       # credits check, outermost context only
config/billing.php                                     # onboarding_credit_allowance, onboarding_validity_months, alert thresholds
database/migrations/2026_12_02_000001_create_credit_tables.php
database/migrations/2026_12_02_000002_create_credit_alerts_table.php
database/migrations/2026_12_02_000003_create_notifications_table.php
database/migrations/2026_12_02_000004_add_topup_to_orders_table.php
database/seeders/DatabaseSeeder.php                    # onboarding grants for seeded hotels; dev top-up pack
lang/en/billing.php, lang/ar/billing.php               # credits messages; guest reply in both
routes/api.php                                         # 8 routes
routes/superadmin.php                                  # 5 routes
routes/console.php                                     # ExpireCreditGrantsJob every 15 min
tests/
├── Feature/Billing/Credit*Test.php, OnboardingAllowanceTest.php, TopupPurchaseTest.php, OptionalAiRefusalTest.php
├── Feature/AiPlatform/AiAdvisorCreditsTest.php
├── Feature/Concierge/WhatsAppCreditsExhaustedTest.php
├── Feature/Knowledge/KnowledgeCreditsTest.php
├── Feature/Recommendations/ProactiveCreditsTest.php
├── Feature/Core/NotificationControllerTest.php
├── Feature/Superadmin/CreditAdministrationTest.php
├── Feature/Invariants/CreditsNeverBlockTest.php       # new: never-blocked list, fails by name
├── Feature/Invariants/TenantIsolationTest.php         # credits, entries, notifications
├── Feature/Invariants/SubscriptionRouteInventoryTest.php   # notification read routes opt out
└── Inventory/entry_points.php                         # new routes and the job
```

**Structure Decision**: The existing Laravel layers. Credits join the `Billing` module that
spec 034 created: controllers in `app/Http/Controllers/Billing/`, services in
`app/Services/Billing/`, tests in `tests/Feature/Billing/`. Notifications are a cross-module
user feature and go in `Core/`. Super-admin endpoints sit in `Superadmin/` beside the
subscription administration.

## Design Notes

- **One writer**: only `CreditLedger` writes `credit_grants`, `credit_entries` and
  `credit_balances`. It always takes the account's balance row lock first, so grants, debits,
  expiries and adjustments are serialized per account.
- **Debits ride metering**: `MeteringService::record()` calls `CreditLedger::debitFor($event)`
  in a savepoint inside its own transaction. A failed debit is reported and never loses the
  meter event; reconciliation shows it.
- **Refusal at one point**: `AiCostContext::for()` checks credits for the outermost context only,
  after the read-only check and before the spend ceiling. Proactive sends, which make no AI call,
  check `CreditBalances::available()` themselves.
- **Guest path never silent**: the WhatsApp job handles `CreditsExhaustedException` before the
  generic refusal: it escalates, sends the fixed reply at most once per 24 hours, and makes no
  AI call and no debit.
- **Grants from events**: a synchronous listener inside spec 034's locked transactions, so a
  period never exists without its grant.
- **Cache, then truth**: `remaining`, `balance` and `overdraft` are caches. `CreditLedger::rebuild()`
  recomputes them from entries. A test and the reconciliation report compare the two.

## Corrections to the spec

Found while planning, from the code.

| Spec | This plan | Source |
| --- | --- | --- |
| FR-017: proactive messages "refused before any provider call" | Proactive sends make no AI call (their text is written at generation), so `SendProactiveMessageJob` checks the balance and skips with `credits_exhausted` | [R6](research.md#r6-the-0-credit-refusal) |
| US2-1: refusal "with a clear message" | The advisor answers `402 credits_exhausted`. The other refusals keep `503` | [R6](research.md#r6-the-0-credit-refusal) |
| D20 "guest reply 1" vs an advisor turn | Both meter `ai_messages`, so they share one rate. Pricing them apart needs a new meter feature, which isn't needed now | [R2](research.md#r2-which-meter-features-cost-credits) |
| Clarification: hotel-started messages take `whatsapp_outbound` | Proactive messages are sent only inside WhatsApp's 24-hour window (`OUTSIDE_WINDOW` skip), where Meta may not charge. The rate is applied as decided, and the dev catalogue seeds it at 0 until templates exist | [R2](research.md#r2-which-meter-features-cost-credits) |
| Trial rates | A trial has no terms snapshot, so it debits at the latest published credit-rate set | [R3](research.md#r3-which-rates-apply) |

## As built (2026-12-02)

Where the implementation differs from the design above, simpler and with the same behaviour:

| Plan | Built |
| --- | --- |
| `CreditPolicy` | Two abilities on `SubscriptionPolicy`: `viewCredits` (any admin of the account) and the existing `change` (owner) for top-ups |
| Listener registered in `AppServiceProvider` (T028) | Found by Laravel's event discovery through its `handle*` method types |
| `credit_balances.period_opening_balance`, `period_granted` | Dropped: what a period had is *used + left*, so grants and expiries move it with no tracking (`CreditAlerts`, `CreditStatement`) |
| `credit_entries.debit_id`, `repays_entry_id` | Dropped: the parts of one debit share their meter event; a repayment names its grant |
| Grant morph `source_type/source_id` | `origin_type/origin_id` (`source` is the grant source column) |
| `CreditLedger` calls from `Hotel::booted()` | `HotelCreditObserver`, through `CreditLedger::safely()` |
| Credit check in `SendProactiveMessageJob` | A guardrail in `ProactiveGuardrails`, beside every other skip reason |
| A grant that leaves the account past a threshold sends a notice | Notices are sent only when credits are spent or expire; a grant only re-arms |
| Trial expired, then plan granted, at activation | Plan granted first, then the trial expires, so the account is never seen at 0 in between |
| `GET /credits/entries` in `CreditController` | Its own `CreditEntryController`, so `GenericIndexRequest` resolves `CreditEntry` |
| Reconciliation `usage_without_meter` | AI usage logs are shown as call counts per capability (through `AiUsageSummary`); they record provider calls, not actions, so they are not matched one to one |
| `GET /credits/accounts?below_percent=` | `?max_balance=`, lowest balance first |
| Memory extraction "ends without retry" | It keeps its existing daily retry rounds (`pending_retry`, `last_error: credits_exhausted`), then `skipped_credits_exhausted` |
| Unknown WhatsApp sender gets the fixed reply | Unknown senders are already ignored before any reply; only guests get it, and staff on the WhatsApp advisor get the credits message |
| `credit_alert_thresholds` config | Not added: the thresholds are fixed at 80 and 100 by the spec |

## Documentation

- **Create**: `docs/credits-api-documentation.md` (balance, entries, usage, top-ups),
  `docs/notifications-api-documentation.md`, `docs/latest-changes-2026-12-02.md` (the advisor's
  `402`, new failure and skip reasons, the notification list).
- **Modify**: `docs/superadmin-billing-api-documentation.md` (credits routes),
  `docs/subscriptions-api-documentation.md` (top-up order kind), the knowledge, proactive and
  AI-advisor docs (new refusal outcomes), `docs/staff-roles-api-documentation.md` (credits are
  admin-only, not a grantable permission).
- **Modify**: `CLAUDE.md`: a new cost-driver meter is debited automatically; credits are
  checked in `AiCostContext::for()`; the never-blocked invariant.
- Frontend changes follow from a changes document after implementation.

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| Admin-facing credit messages, the 80 %/100 % mail and the in-app notice text are English only (Internationalization) | Nothing in `app/` sets a request or user locale, so no admin-facing message can be served in Arabic today (same finding as specs 024 and 034). Clients can translate from `body.reason` and the notification `type` and `data`. The guest-facing reply is in both languages | Adding locale selection for staff users is a platform change outside this spec |
