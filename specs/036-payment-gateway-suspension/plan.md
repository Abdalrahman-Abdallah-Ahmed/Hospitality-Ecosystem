# Implementation Plan: Payment Gateway Contract & Billing Suspension

**Branch**: `036-payment-gateway-suspension` | **Date**: 2026-12-05 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/036-payment-gateway-suspension/spec.md`

## Summary

Collect what spec 034's orders say is owed, and give unpaid platform charges a consequence.
A provider-agnostic `PaymentGateway` contract (checkout, saving a method, one charge, webhook
parsing, receipts) ships with two drivers: `none` (the MVP default, "online payment not
available") and `fake` (tests and local dev). Webhooks are signature-checked, stored once per
provider event, and processed on a queue. Every confirmed payment, whether online or recorded
by hand by a super admin, goes through spec 034's `SubscriptionPayments::confirmPaid()`, which
now also writes a `payments` row and settles the account's billing standing in the same
transaction.

A platform order gets a `due_at` (7 days, or at once when its single automatic charge fails).
An overdue order puts an `active` subscription in `grace` for 14 days. If the order is still
unpaid after that, the subscription becomes `billing_suspended`, which joins the read-only
states: writes answer `402`, AI stops, and renewal pauses. After 60 days it becomes `expired`.
Paying or voiding the last overdue order lifts grace or suspension at once. Billing suspension
never touches the manual suspension columns. See [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.4, Laravel 13

**Primary Dependencies**: Sanctum, the database queue, Laravel Notifications (`mail`,
`database`), Laravel `Manager` for driver selection, Pest 4. No new package: no provider SDK
is bound (D26).

**Storage**: PostgreSQL. Four new tables (`payments`, `payment_attempts`, `payment_methods`,
`gateway_events`), five columns on `subscriptions`, one on `orders`. See
[data-model.md](data-model.md).

**Testing**: Pest feature tests on real Postgres, mostly in `tests/Feature/Billing/`, plus
`Superadmin/`, `AiPlatform/` (advisor refusal reason) and the invariants
([quickstart.md](quickstart.md)).

**Target Platform**: Linux server. Three new jobs on the existing `default` lane, one of
them scheduled every 15 minutes. No new worker.

**Project Type**: JSON API web service

**Performance Goals**: The webhook answers after one insert and one dispatch. Confirming a
payment adds one insert and one indexed overdue check to the existing transaction. The
read-only middleware query is unchanged; the enum just has one more value. The standing job
touches only subscriptions with overdue orders or dates due, through indexes on `due_at`,
`grace_ends_at` and `billing_suspension_ends_at`.

**Constraints**: No provider bound; the `fake` driver is refused in production. No shipped
migration edited. No backfill (no production data). Provider tokens are encrypted and never
serialized. Hotel responses never show provider names, fees or payloads. `TenantContext`,
`ResolveTenant` and the `Permission` enum don't change.

**Scale/Scope**: 13 new routes (4 tenant, 1 webhook, 8 super admin), 2 migrations, 4 models,
6 new enums, 1 contract with 2 drivers and 3 value objects, 2 new services
(`BillingStanding`, `PaymentAttempts`), 3 jobs, 3 notifications, 5 controllers. About 12
existing files change: `SubscriptionPayments`, `Orders`, `Subscriptions`,
`AdvanceSubscriptionsJob`, `SubscriptionState`, `EnsureSubscriptionActive`,
`SubscriptionInactiveException`, `TopupController`, `SubscriptionController`/`PlanChanges`,
`Superadmin\OrderController`, `CreditAlerts` (recipient extraction), and the subscription,
order and account resources.

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| Principle | Result | Evidence |
| --- | --- | --- |
| I. PMS system of record | Pass | Payments are structured billing records. Billing suspension makes an account read-only through the same mechanism as an expired trial; it deletes nothing |
| II. Preserve and Evolve | Pass | Reuses `confirmPaid()` (designed by spec 034 for this), `Subscriptions::locked()/audit()/expire()`, `EnsureSubscriptionActive`, the read-only AI refusal, `Orders::void()`, the `trial_reminders_sent` reminder pattern, `PlatformAlerts`, the spec 035 notification list, `SubscriptionPolicy`, `GenericQuery`, `Freezable`. `mark-paid` stays as a manual payment with method `other` |
| III. Tenant Isolation | Pass | Billing is account-level. Tenant reads go through the caller's subscription (`ResolvesSubscription`), so another account's order is `404`. The webhook and the three jobs are cross-account by nature and are listed in the entry-point inventory with their reason, never by widening a hotel scope. Isolation tests added |
| IV. Permission-Based Authorization | Pass | Billing stays outside the enum (CLAUDE.md item 4: money-bearing, account-level). Paying and saving a method are owner-only (D30, `SubscriptionPolicy::change`), viewing is for admins. Owner writes carry `not_impersonating`. Super-admin actions live in `routes/superadmin.php`; no bypass in a hotel policy |
| V. AI through tools | Pass | No AI or tool changes; a billing-suspended account is refused before any agent runs, as for `expired` |
| VI. Auditability | Pass | Every state change writes a `billing.*` platform event with its trigger (FR-023). Payments name the super admin for manual records. Attempts and events are never deleted. Bad-signature requests go to the application log (Sentry), not the audit log, so unsigned traffic cannot flood it |
| VII. Data integrity and idempotency | Pass | Unique `(provider, provider_event_id)`; unique payment per order; partial unique index for the one automatic charge; `confirmPaid()` stays idempotent per reference; state changes run under the subscription row lock and in the payment's transaction; the standing job is idempotent per moment |
| VIII. Tested at the boundary | Pass | Feature tests per story, a shared driver contract test, isolation, authorization, and the route and job inventories ([quickstart.md](quickstart.md)) |
| IX. Spec-driven delivery | Pass | Master plan v1.1 Phase 15, SPEC-112 |
| MVP Boundary / rule 19 (v3.0.1) | Pass | Platform billing of hotel accounts through a payment gateway, which the constitution puts in scope. It never writes to the guest transaction ledger |
| Internationalization | **Justified deviation** | Billing notices and API messages are English only, as in specs 034/035. See [Complexity Tracking](#complexity-tracking) |
| Security: least privilege, secrets | Pass | Provider tokens use an `encrypted` cast and are hidden. The webhook trusts nothing before signature verification. The `fake` driver is refused in production. A test scans hotel responses for provider fields (FR-028) |
| API Design: breaking changes documented | Pass | `402 reason: billing_suspended`, the `409 overdue_orders` on plan choice, and top-ups in grace go into `docs/latest-changes-2026-12-05.md` |
| Notifications | Pass | Queued, after commit, deduplicated by notice keys on the subscription; the automatic charge is attempted once by a database constraint |
| Rule 22: new architecture justified | Pass | New tables only for concepts nothing holds today (payments, attempts, saved methods, provider events). The state machine uses the existing subscription states |
| Rule 24: retryable events idempotent | Pass | Webhooks are deduplicated by event id, payments by order, and the charge by the partial unique index |

**Gate result**: Pass, with one justified deviation.

**Post-design re-check**: Pass, no change. The design added one public route (the webhook)
outside `api.key`. It follows the WhatsApp precedent: it verifies the signature before reading
the body, is throttled, and returns `404` while no provider is configured.

## Project Structure

### Documentation (this feature)

```text
specs/036-payment-gateway-suspension/
├── spec.md
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── payments-api.md
│   ├── superadmin-payments-api.md
│   └── gateway-contract.md
├── checklists/
│   └── requirements.md
└── tasks.md             # /speckit-tasks, not created here
```

### Source Code (repository root)

```text
app/
├── Contracts/Billing/PaymentGateway.php                     # new
├── Enums/
│   ├── PaymentMethodKind.php, PaymentAttemptTrigger.php, PaymentAttemptStatus.php,
│   │   GatewayEventType.php, GatewayEventStatus.php, BillingNoticeKind.php      # new
│   └── SubscriptionState.php                                # readOnly() + BILLING_SUSPENDED
├── Exceptions/Billing/
│   ├── OnlinePaymentUnavailable.php, GatewayUnavailable.php, InvalidGatewaySignature.php  # new
├── Exceptions/SubscriptionInactiveException.php            # reason() by state
├── Http/
│   ├── Controllers/
│   │   ├── Billing/OrderPaymentController.php               # new: pay
│   │   ├── Billing/PaymentController.php                    # new: index
│   │   ├── Billing/PaymentMethodController.php              # new: setup, destroy
│   │   ├── Billing/GatewayWebhookController.php             # new
│   │   ├── Billing/TopupController.php                      # allow GRACE
│   │   ├── Billing/SubscriptionController.php               # 409 overdue_orders from expired
│   │   ├── Superadmin/OrderController.php                   # mark-paid → manual payment; recordPayment
│   │   ├── Superadmin/PaymentController.php                 # new: payments, attempts, account events
│   │   ├── Superadmin/GatewayEventController.php            # new: index, show
│   │   ├── Superadmin/BillingOverdueController.php          # new: overdue list
│   │   └── Superadmin/AccountSubscriptionController.php     # extendGrace
│   ├── Middleware/EnsureSubscriptionActive.php              # reason by state
│   ├── Requests/Billing/PayOrderRequest.php, Requests/Superadmin/Billing/RecordPaymentRequest.php,
│   │   ExtendGraceRequest.php                               # new
│   └── Resources/Billing/PaymentResource.php, PaymentMethodResource.php,
│       Superadmin/GatewayEventResource.php, PaymentAttemptResource.php           # new;
│       SubscriptionResource, OrderResource, Superadmin/AccountResource          # extended
├── Jobs/Billing/
│   ├── ProcessGatewayEventJob.php                           # new, default lane, cross-account
│   ├── ChargeOrderJob.php                                   # new, default lane, one attempt
│   ├── EnforceBillingStandingJob.php                        # new, scheduled every 15 min
│   └── AdvanceSubscriptionsJob.php                          # renew ACTIVE and GRACE
├── Models/Payment.php, PaymentAttempt.php, PaymentMethod.php, GatewayEvent.php   # new
├── Models/Order.php, Subscription.php                       # due_at, overdue scope; standing dates, casts
├── Notifications/BillingStandingNotification.php, PaymentFailedNotification.php,
│   PaymentReceivedNotification.php                          # new, mail + database, queued
├── Providers/AppServiceProvider.php                         # bind PaymentGateway via PaymentGateways
├── Services/Billing/
│   ├── Gateway/PaymentGateways.php                          # new, Manager
│   ├── Gateway/Drivers/NullGateway.php, FakeGateway.php     # new
│   ├── Gateway/CheckoutSession.php, ChargeResult.php, GatewayEventData.php, PaymentDetails.php  # new
│   ├── BillingStanding.php                                  # new: enterGrace, suspend, settle, expire, extendGrace
│   ├── PaymentAttempts.php                                  # new: start checkout/charge, record outcome
│   ├── GatewayEvents.php                                    # new: apply one event (used by the job)
│   ├── SubscriptionPayments.php                             # payment row + settle()
│   ├── Orders.php                                           # due_at; dispatch ChargeOrderJob; void → settle()
│   ├── Subscriptions.php                                    # renew in GRACE; restart period on lift
│   └── CreditAlerts.php                                     # recipients → AccountRecipients
└── Support/Billing/AccountRecipients.php                    # new, shared by credit and billing notices
config/billing.php                                           # windows, grace, suspension, reminders, gateway
database/migrations/2026_12_05_000001_add_billing_standing_to_subscriptions_and_orders.php
database/migrations/2026_12_05_000002_create_payment_tables.php
lang/en/billing.php                                          # payment and standing messages
routes/api.php                                               # 4 tenant routes + webhook
routes/superadmin.php                                        # 8 routes
routes/console.php                                           # EnforceBillingStandingJob every 15 min
tests/
├── Feature/Billing/OrderCheckoutTest.php, GatewayWebhookTest.php, AutomaticChargeTest.php,
│   BillingStandingTest.php, BillingSuspensionTest.php, BillingRestoreTest.php,
│   PaymentAuthorizationTest.php, PaymentVisibilityTest.php, PaymentGatewayContractTest.php
├── Feature/Billing/TopupPurchaseTest.php, ReadOnlyAccountTest.php      # extended
├── Feature/Superadmin/ManualPaymentTest.php, BillingOverdueTest.php
├── Feature/AiPlatform/AiAdvisorCreditsTest.php                         # billing_suspended reason
├── Feature/Invariants/SubscriptionRouteInventoryTest.php, TenantIsolationTest.php
└── Inventory/entry_points.php                                          # webhook + 3 jobs
```

**Structure Decision**: The existing Laravel layers and the `Billing` module from specs
034/035: tenant controllers in `app/Http/Controllers/Billing/`, services in
`app/Services/Billing/` (the gateway under `Gateway/`), tests in `tests/Feature/Billing/`.
Super-admin endpoints sit in `Superadmin/` beside order and subscription administration. The
gateway interface goes in `app/Contracts/`, the place Laravel uses for interfaces.

## Design Notes

- **One way to pay**: gateway events, owner charges and super-admin records all end in
  `confirmPaid()`, which writes the payment, applies spec 034/035 effects, and calls
  `BillingStanding::settle()`. `Orders::void()` calls `settle()` too, so a void lifts in the
  same way.
- **One definition of overdue**: `Order::scopeOverdue()`. Entering grace, lifting, the
  plan-choice block, the owner's view and the super-admin list all read it.
- **One writer of standing**: only `BillingStanding` moves a subscription into or out of
  `grace` and `billing_suspended`, under `Subscriptions::locked()`. `Subscription` stays
  unfillable.
- **Drivers do no I/O to our DB**: `PaymentAttempts` and `GatewayEvents` record everything;
  drivers only talk to the provider, so the `fake` driver proves the whole platform side.
- **Lock order**: order row, then subscription row (as `confirmPaid()` already does). The
  standing job locks only subscriptions, so it cannot deadlock with a payment.

## Corrections to the spec

Found while planning, from the code.

| Spec | This plan | Source |
| --- | --- | --- |
| US6-1: refused signatures "logged for super admins" | Logged to the application log (Sentry), not the audit event log, so unsigned traffic cannot flood it | [R2](research.md#r2-webhook-intake) |
| FR-026: manual record has a "received date" | `payments.received_at` holds it; `orders.paid_at` stays the moment it was recorded, so credit validity and state changes never run in the past | [R3](research.md#r3-one-confirmation-path-now-with-a-payment-record) |
| US5-2 / FR-023a: the one automatic charge | An owner's "pay with saved method" is a separate attempt; its failure answers `422` and does not start grace by itself (the order's own `due_at` still does) | [contracts/payments-api.md](contracts/payments-api.md) |
| Grace keeps service "as in `active`" | Renewal currently runs only for `active`; it is extended to `grace`. `cancel()` stays `active`-only, so an account in grace pays before cancelling | [R5](research.md#r5-the-state-machine) |
| Clarification: top-ups in grace | `TopupController` refuses anything but `active` today; it changes to `active` or `grace` | [R5](research.md#r5-the-state-machine) |
| AI refused "as for `expired`" | Same exception (`SubscriptionInactiveException`); its reason becomes `billing_suspended` for that state, so clients can say why | [contracts/payments-api.md](contracts/payments-api.md) |
| FR-024: failed-charge notice "with a way to start checkout" | The notification carries `order_id`; the frontend links to its pay action. No signed payment links by mail | [R9](research.md#r9-notices) |

## As built (2026-12-05)

Where the implementation differs from the design above:

| Plan | Built | Why |
| --- | --- | --- |
| Positive `adjustment` orders get a `due_at` (R4) | Only `period`, `upgrade` and `hotel_added` orders do | `confirmPaid()` and `Orders::void()` both refuse the `adjustment` kind (spec 034), so an overdue adjustment could never be settled and would hold an account in grace for good |
| `gateway_events` keeps only the raw `payload` | Also `provider_reference`, `failure_reason` and `method` (encrypted), as the driver normalized them | So nothing outside a driver reads the provider's payload (FR-001); the fake driver strips the method token from the stored payload |
| `filter[overdue]` through `GenericQuery` | A small `OrderIndexRequest` adds `overdue` as a virtual filter that `OrderController` applies | `GenericIndexRequest` refuses unknown filter columns |
| The super-admin subscription view extends `SubscriptionResource` | `AccountSubscriptionController::respond()` adds `payment_method` (with `provider`) and `online_payment_provider` to the hotel resource's body | The hotel resource must never carry the provider (FR-028) |
| `GatewayEventController::forAccount` | `Superadmin\PaymentController` serves an account's payments, attempts and events; `GatewayEventController` serves the platform list and one event | One controller per scope |
| Reminder bookkeeping in the job | `BillingStanding::remindOnce()`, under the subscription lock | The only writer of standing stays the only writer of its notice keys |
| `suspend()` at grace end | Lifts instead when nothing is overdue any more | Safety net for an order paid in a way that missed `settle()` |
| Expiry after billing suspension | `billing.billing_expired` (with `reason: billing`) and then the existing `expire()` and its `billing.expired` event | Reuses spec 034's transition unchanged |
| `TenantIsolationTest` entries (T038) | Isolation is proven in `PaymentAuthorizationTest` (another account's payments) and `OrderCheckoutTest` (another account's order is `404` on pay), which the route inventory names | Billing is account-level; the generic hotel isolation dataset does not fit it |
| `AiAdvisorCreditsTest` extended (T050) | `BillingSuspensionTest` calls `AiCostContext::for()` and checks the `billing_suspended` reason; the advisor's `POST` is refused earlier by `subscription_active` with the same reason | Same behaviour, one place |
| Fake driver outcomes | Also `willBeUnavailable()` and `refuseCurrency()` | To test a provider outage (the one failed try) and an unsupported currency |
| Code review (2026-12-05) | A charge of the saved method refuses to start while another saved-method or automatic charge of the order is pending (`409 payment_in_progress`), under the order lock; a success for an order already paid or voided is kept as `duplicate_payment` and alerted for a refund, never thrown back at the webhook; a success wins over an earlier `abandoned` or `failed`; an automatic charge that fails later by webhook takes the same path as an immediate decline; an owner charge that hits a provider outage closes its attempt; an event naming only our attempt finds its order through it; resuming a cancelled subscription with an overdue order starts a full grace from the resume; `received_at` may be earlier today with a time; the overdue list is paged and sorts by total only within one currency | Findings 1–7 of the code review |
| Lock order | Order, then attempt, then subscription, in every payment path | Avoids deadlocks between a webhook and an owner's payment |
| Payment bodies | `PaymentStartResource` for checkout, saved-method and setup answers; the super-admin subscription view adds the provider fields in `Superadmin\Billing\SubscriptionResource` | CLAUDE.md: every body goes through a Resource (review finding 8) |
| Simplify pass (2026-12-05) | `Orders::void()` and `Subscriptions::resume()` raise `OrderVoided` / `SubscriptionResumed`, handled by `SettleBillingStanding`, instead of resolving `BillingStanding` inline (no dependency cycle); state and kind rules live on the enums (`SubscriptionState::renewing()`, `isPaying()`, `readOnlyReason()`; `OrderKind::isPayable()`, `fallsDue()`); `PaymentGateway::available()` replaces comparing the driver name to `none`; `confirmPaid()` takes required `PaymentDetails` and throws `OrderNotPayable`, which `succeed()` catches for duplicates; one `PaymentNotification` with a kind; `PaymentMethod::activeFor()` / `markRemoved()`; `Subscription::overdueOrders()`, `oldestOverdueOrder()`, `overdueSummary()` (one query) and `Order::scopeOverdueTotals()`; `Reminders` shared by the trial and billing reminders; standing notices resolve recipients after commit | Reuse, simplification, efficiency and altitude review |
| Second code review (2026-12-05) | Payment attempts pending past `billing.gateway.pending_minutes` (30) are closed when a new payment starts (a stale automatic charge counts as its failed try); any exception from a charge closes its attempt; the automatic charge locks the order and is skipped while the owner is paying, or when the saved method belongs to another provider; an open checkout blocks a saved-card charge; `succeed()` is idempotent per attempt whatever reference the webhook carries; a voided order never starts grace (`enterGrace()` checks the account is really overdue); suspension expiry commits in one transaction; the super-admin order list loads payment state (`Order::scopeWithPaymentState()`); cancelling in grace answers `409 overdue_orders` (cancelled accounts start no grace, so it would escape the debt); a saved method is removable whatever driver is configured | Findings 1–10 of the second code review |
| `SoftDeletes` on the payment models | Not used; CLAUDE.md now records billing records as the exception | They are evidence and never deleted, like orders and the credit ledger (review finding 9) |

## Documentation

- **Create**: `docs/payments-api-documentation.md` (pay, payments, payment method, webhook,
  notification types), `docs/latest-changes-2026-12-05.md` (`402 billing_suspended`,
  `409 overdue_orders`, top-ups in grace, new subscription and order fields).
- **Modify**: `docs/subscriptions-api-documentation.md` (states `grace` and
  `billing_suspended`, the `billing` block, `due_at`), `docs/superadmin-billing-api-documentation.md`
  (manual payments, events, overdue list, extend grace), `docs/superadmin-accounts-api-documentation.md`
  (billing vs manual suspension), `docs/credits-api-documentation.md` (top-ups in grace),
  `docs/staff-roles-api-documentation.md` (payments are admin-only, not grantable).
- **Modify**: `CLAUDE.md`: payments go only through `confirmPaid()`; standing changes only
  through `BillingStanding`; provider code only inside a gateway driver; the webhook route is
  outside `api.key` on purpose.
- Frontend changes follow from a changes document after implementation.

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| Billing notices and API messages are English only (Internationalization) | Nothing in `app/` sets a locale for staff users, so no admin-facing message can be served in Arabic today (same finding as specs 024, 034, 035). Clients translate from `body.reason` and the notification `type` | Adding locale selection for staff users is a platform change outside this spec |
