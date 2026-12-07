# Implementation Plan: Kashier Payment Sessions

**Branch**: `038-kashier-payment-sessions` | **Date**: 2026-12-06 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/038-kashier-payment-sessions/spec.md`

## Summary

This binds the first real payment provider, Kashier, behind spec 036's `PaymentGateway`
contract.

**The `kashier` driver**:

- opens a Kashier payment session for an order. Our attempt id is the Kashier `order`
  reference. Cards are never saved. Card and wallet payments with 3DS are allowed.
- sends the owner there by a full-page redirect.
- verifies Kashier's `x-kashier-signature` webhooks. They are HMAC-SHA256 over the sorted
  `signatureKeys`, keyed with the payment API key.
- asks Kashier directly for a session's result when no webhook has come.

**What else changes, beyond the new driver**:

1. **One new contract method**, `fetchResult()`. Its result goes through the same event
   storage and processing as a webhook, so a webhook and a status check can never pay twice.
2. **One open session per order.** `startCheckout()` returns the open session instead of
   abandoning it. Older pending attempts stay checkable.
3. **An owner-facing route**, `GET /api/subscription/payment-attempts/{attempt}`, for the
   return screen. It refreshes a pending attempt, at most once per 10 seconds.
4. **A job every five minutes** that refreshes pending attempts and abandons them 24 hours
   after their session expired.

Payments, confirmation, billing standing and notices are spec 036's, unchanged. See
[research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Laravel HTTP client (`Http`, faked in tests), the `PaymentGateways`
`Manager`, database queue, Pest 4. No new package; Kashier has no official SDK for sessions.

**Storage**: PostgreSQL. One migration adds `checkout_url` and `expires_at` to
`payment_attempts`, with an index on `(status, expires_at)`. There are no new tables. See
[data-model.md](data-model.md).

**Testing**: Pest feature tests in `tests/Feature/Billing/` against real Postgres. Kashier is
faked with `Http::fake()` serving JSON fixtures recorded from test mode
(`tests/Fixtures/Kashier/`). The invariants in the full run cover the new route and job.

**Target Platform**: Linux server. The new scheduled job runs on the existing `default` lane.
No new worker.

**Project Type**: JSON API web service

**Performance Goals**:

- Starting a payment makes one Kashier call, or none when an open session is reused.
- The webhook path is unchanged: one insert and one dispatch.
- Each status read makes at most one Kashier call per 10 seconds per attempt.
- The five-minute job only touches pending attempts inside their check window, through the
  `(status, expires_at)` index.

**Constraints**:

- Keys are read only in the driver, through `config()`, and never appear in logs, payloads or
  responses.
- Nothing from the browser redirect is trusted.
- No shipped migration is edited, and there is no backfill (no production data).
- `TenantContext`, `Permission` and the middleware stack are unchanged.
- The `fake` and `none` drivers keep working, and spec 036 tests still pass, except the
  intended open-session change.

**Scale/Scope**:

- 1 driver
- 1 contract method, with implementations in 3 drivers
- 1 migration
- 1 new route and 1 changed route
- 1 controller, 1 resource, 1 job
- 1 shared intake service, extracted from the webhook controller
- about 6 existing files change: `PaymentGateway`, `PaymentGateways`, `FakeGateway`,
  `NullGateway`, `PaymentAttempts`, `GatewayWebhookController`, plus config, routes and
  console
- the docs listed below

## Constitution Check

*GATE: checked before Phase 0 and again after Phase 1. Passes, with no violations.*

| Principle | How the plan complies |
| --- | --- |
| I. PMS is the system of record | Payments stay in spec 036's tables. Kashier is never read as the source of truth beyond a verified result for one attempt. |
| II. Preserve and evolve | It reuses the contract, attempts, `gateway_events`, `ProcessGatewayEventJob`, `GatewayEvents`, `confirmPaid()`, the webhook route and the notices. The only behaviour change is the open-session reuse (R6). Its migration path: spec 036's tests are updated, and it is listed in the latest-changes doc. |
| III. Tenant isolation | Billing data is account-level (`hotel_group_id`). The attempt route resolves only attempts of the caller's subscription (`404` otherwise). The new job is account-level like `ProcessGatewayEventJob`: listed `cross_hotel` in `tests/Inventory/entry_points.php`, and in `JobSuspensionInventoryTest`, because a payment must land even for a suspended account. |
| IV. Permission-based authorization | There is no new permission: billing stays out of staff roles (spec 036, D30). The new `GET` uses `SubscriptionPolicy::view` (any admin of the account). `/pay` keeps `change` (owner) and `not_impersonating`. There is no super-admin bypass. |
| V. AI through tools | Not touched. |
| VI. Auditability and observability | Refused webhooks go to the application log. Mismatches, refunds and unmatched events raise platform alerts (existing). Each payment is in the event log through `confirmPaid()` (existing). The driver logs Kashier HTTP failures without keys. |
| VII. Integrity and idempotency | The event key is `{event}:{transactionId}:{status}`. The webhook and the status check share one `firstOrCreate` intake. The `orders` row lock makes "one open session" atomic. A success is never undone. |
| VIII. Tested at the domain boundary | The driver contract runs over 3 drivers. Webhook replay, signature, mismatch, open session, status check, job, isolation (`404` cross-account) and `403` for employees are all tested. |
| IX. Spec-driven | Spec, then clarify (4 answers), then this plan. One spec change from planning: FR-012 now says "refused" instead of "stored as mismatch" (R5). |
| Security & privacy | No card data touches the platform (`saveCard` is not sent, `retrieveSavedCard: false`). Keys are only in env/config. The owner's email goes to Kashier as the payer email, which the payment needs. The payload keeps the card brand and masked number only. |
| Financial scope | Platform billing only. Nothing touches the guest transaction ledger. |

**Post-design re-check (after Phase 1)**: passes. The design adds no table, permission or
middleware. The one new tenant route is covered by `CrossTenantRouteTest` /
`EntryPointInventoryTest`, and the one new job by `QueueLaneTest`, `JobTenantIsolationTest`
and the inventories.

## Project Structure

### Documentation (this feature)

```text
specs/038-kashier-payment-sessions/
├── plan.md              # This file
├── research.md          # Phase 0: Kashier API decisions, R1–R11
├── data-model.md        # Phase 1: payment_attempts columns, event keys
├── quickstart.md        # Phase 1: automated and test-mode validation
├── contracts/
│   ├── gateway-contract.md   # fetchResult(), the kashier driver
│   └── payments-api.md       # /pay changes, GET payment-attempts/{id}, webhook, operator setup
├── checklists/requirements.md
└── tasks.md             # Phase 2 (/speckit-tasks)
```

### Source Code (repository root)

```text
app/
├── Contracts/Billing/PaymentGateway.php                  # + fetchResult()
├── Services/Billing/
│   ├── Gateway/
│   │   ├── PaymentGateways.php                           # + createKashierDriver()
│   │   └── Drivers/
│   │       ├── KashierGateway.php                        # NEW
│   │       ├── FakeGateway.php                           # + fetchResult(), willReport()
│   │       └── NullGateway.php                           # + fetchResult()
│   ├── GatewayEventIntake.php                            # NEW: the firstOrCreate moved out of the webhook controller
│   └── PaymentAttempts.php                               # open-session reuse; failed attempt on GatewayUnavailable; refresh(); abandonExpired()
├── Http/
│   ├── Controllers/Billing/
│   │   ├── GatewayWebhookController.php                  # uses GatewayEventIntake
│   │   ├── OrderPaymentController.php                    # 200 + reused when an open session is returned
│   │   └── PaymentAttemptController.php                  # NEW: show (refresh if pending)
│   └── Resources/Billing/
│       ├── PaymentStartResource.php                      # + reused
│       └── PaymentAttemptStatusResource.php              # NEW
├── Jobs/Billing/RefreshPendingPaymentAttemptsJob.php     # NEW: default lane, every 5 min
└── Models/PaymentAttempt.php                             # + checkout_url, expires_at, isOpen()

config/billing.php                                        # gateway.kashier.*, gateway.status_check_*
database/migrations/2026_12_06_000001_add_session_fields_to_payment_attempts.php
routes/api.php                                            # GET /subscription/payment-attempts/{attempt}
routes/console.php                                        # schedule the refresh job
lang/en/billing.php, lang/ar/billing.php                  # any new owner-facing text

tests/
├── Fixtures/Kashier/                                     # NEW: recorded test-mode responses, scrubbed
├── Feature/Billing/
│   ├── PaymentGatewayContractTest.php                    # + kashier, + fetchResult cases
│   ├── KashierGatewayTest.php                            # NEW: session request/response, config, currencies
│   ├── KashierWebhookTest.php                            # NEW: signature, mapping, replay, mismatch, refund
│   ├── OrderCheckoutTest.php                             # open-session reuse (updates the abandon expectation)
│   ├── PaymentAttemptStatusTest.php                      # NEW: route, refresh, isolation, 403
│   ├── RefreshPendingPaymentAttemptsJobTest.php          # NEW
│   └── KashierSecretsTest.php                            # NEW: SC-006
└── Inventory/entry_points.php                            # + job, + route

docs/payments-api-documentation.md                        # /pay reused, attempt status route, return step, Kashier operator setup
docs/latest-changes-2026-12-06.md                         # open-session behaviour, new route (append)
.env.example                                              # KASHIER_* names only, no values
```

**Structure decision**: Use the existing Laravel layout and spec 036's billing folders.
Kashier code lives only in `KashierGateway` and its config block (FR-001, SC-005).

## Implementation notes for tasks

1. **Contract first.** Add `fetchResult()` to the interface, then to `none` and `fake`, and
   extend `PaymentGatewayContractTest`. Spec 036 tests must stay green.
2. **Extract `GatewayEventIntake::record(PaymentGateway, GatewayEventData): GatewayEvent`**
   from the webhook controller. It does reference resolution and `firstOrCreate`. This is a
   pure refactor, proven by `GatewayWebhookTest`.
3. **`PaymentAttempts`**:
   - **Reuse**: under the order lock, if `isOpen()` return the attempt. Otherwise create
     one, and stop abandoning the others.
   - **Failure**: wrap `gateway->checkout()`. On `GatewayUnavailable`, mark the attempt
     `failed` with reason `provider_unavailable` and rethrow.
   - **Save the session**: store `provider_session_id`, `checkout_url` and `expires_at`.
   - **`refresh()`**: `fetchResult()`, then `GatewayEventIntake::record()`. If the event was
     newly created, apply it inline with the same locked transaction the job uses. Make that
     transaction a static helper on the job or a small method on `GatewayEvents`.
   - **`abandonExpired()`**: for the job.
4. **Migration and model**: add the two columns and `PaymentAttempt::isOpen()`.
5. **`KashierGateway`**: build the request from research R3, the signature from R5, the
   mapping table from R5 and the status call from R7. Use `bcmath` or string math for
   amounts, a 10-second timeout and no retry. The config check is in `available()`.
6. **Route, controller and resource** for `GET /subscription/payment-attempts/{attempt}`.
   Wrap the refresh in a `Cache::lock("payment-attempt-refresh:{id}", 10)`. A
   `GatewayUnavailable` during refresh is swallowed: the attempt stays `pending` and the
   error is logged.
7. **The job**: `RefreshPendingPaymentAttemptsJob`, on the `default` lane, `$timeout` 300,
   chunks of 50, each attempt in its own try. Schedule it `everyFiveMinutes()->withoutOverlapping()`
   and add it to `entry_points.php` and `JobSuspensionInventoryTest`.
8. **Docs, `.env.example` and fixtures.** Capture the fixtures from test mode (quickstart
   step 8). Until then, tests use fixtures built from the documented payload; mark them so
   in the fixture README.

## Risks

| Risk | Mitigation |
| --- | --- |
| Kashier's undocumented response fields (session id, status-check shape) differ from the assumptions | Parsing is isolated in two private methods. The fixtures are replaced by real test-mode captures before merge (R11). The quickstart walkthrough is the gate. |
| Kashier treats our JSON webhook reply as unacknowledged | Check with the dashboard "test webhook". The fallback is an empty `200` in the controller for all providers (one line). |
| UUID too long for `order` | Fallback: send the attempt id without dashes (32 chars) and parse it back in the driver. |
| A wallet payment stays `PENDING` beyond 24 h | It is abandoned, but a later verified success still pays the order (spec 036 rule), so the money is never lost. |

## Complexity Tracking

No constitution violations to justify.
