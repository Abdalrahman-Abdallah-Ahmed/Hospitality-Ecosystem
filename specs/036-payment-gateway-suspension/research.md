# Research: Payment Gateway Contract & Billing Suspension

Every decision below was settled from the spec, its clarifications, and the code on `main`
(spec 034 and 035 as built). Nothing is left open.

## R1. The gateway contract

**Decision**: One interface, `App\Contracts\Billing\PaymentGateway`, resolved by a
`PaymentGateways` manager (Laravel `Manager`) from `config('billing.gateway.driver')`:

| Method | Returns | Used by |
| --- | --- | --- |
| `checkout(Order, PaymentAttempt, string $returnUrl)` | `CheckoutSession` (url, provider session id, expires at) | owner pays an order |
| `setupMethod(HotelGroup, string $returnUrl)` | `CheckoutSession` | owner saves a method |
| `charge(Order, PaymentMethod, PaymentAttempt)` | `ChargeResult` (succeeded / failed / pending, provider reference, failure reason) | automatic charge, owner "pay with saved method" |
| `parseWebhook(Request)` | `GatewayEventData` (provider event id, normalized type, order reference, attempt reference, amount, currency, provider reference, method description, raw payload) | webhook intake; throws `InvalidGatewaySignature` |
| `receiptUrl(Payment)` | `?string` | payment listing |
| `supportsCurrency(string)` | `bool` | checkout guard (edge case) |

Normalized event types (`GatewayEventType` enum): `payment_succeeded`, `payment_failed`,
`checkout_expired`, `method_saved`, `method_removed`, `refunded`, `disputed`, `other`.
Every provider-specific field stays inside its driver; the platform passes the provider its
own order id and attempt id as references and matches events by those (edge case "webhook
before the checkout response was saved").

Drivers shipped:

- `none` (default): every call throws `OnlinePaymentUnavailable` (answered `422`,
  `reason: online_payment_unavailable`); its webhook route answers `404`.
- `fake`: deterministic, in-process. A test or local developer tells it to succeed, fail or
  stay pending, and builds signed events with `FakeGateway::event(...)`. Its signature is an
  HMAC with `billing.gateway.fake.secret`. Refused at boot when the app runs in `production`.

**Rationale**: D26 asks for a contract without a provider. Laravel's `Manager` gives
`config`-driven selection and `extend()` for the future real driver with no change outside
it (SC-007). Both shipped drivers run the same contract tests.

**Alternatives**: Laravel Cashier (Stripe/Paddle only, binds a provider, owns its own
subscription tables that would duplicate spec 034); Omnipay (sync charge only, no webhooks or
setup flows, unmaintained).

## R2. Webhook intake

**Decision**: `POST /api/billing/webhooks/{provider}`, outside `api.key` and login (a provider
cannot send our key), like `POST /api/whatsapp`, with `throttle:120,1`. The controller:

1. `404` unless `{provider}` is the configured driver and not `none`.
2. `parseWebhook()`; a bad signature answers `400`, stores nothing, and writes one
   `Log::warning` (Sentry picks it up). No event-log row, so unsigned traffic cannot flood
   the audit log.
3. `GatewayEvent::firstOrCreate(provider, provider_event_id)`; a repeat answers `200` with
   no dispatch (FR-013).
4. Dispatches `ProcessGatewayEventJob` after commit and answers `200` at once (FR-014).

The job runs on the `default` lane, account-level (orders and subscriptions are not
hotel-scoped), listed as `cross_hotel` in `tests/Inventory/entry_points.php` with its reason,
like `AdvanceSubscriptionsJob`. It locks the event row, skips it unless `received`, and sets
the final status (`processed`, `unmatched`, `mismatch`, `ignored`, `failed`). Failures
retry 3 times with backoff; then `failed` and a platform alert.

**Rationale**: matches the WhatsApp intake (constitution: webhook → idempotency → queue).

## R3. One confirmation path, now with a payment record

**Decision**: `SubscriptionPayments::confirmPaid(Order, string $reference, ?PaymentDetails $details = null)`
keeps its idempotency rules and gains, in the same transaction:

1. a `payments` row (unique per order: no partial payments, FR-008), with the method,
   provider, reference, received date and actor from `PaymentDetails` (default: manual,
   method `other`, received now, actor from the session);
2. `BillingStanding::settle($subscription)` after the existing activation and top-up grant
   (R6), so grace or suspension lifts in the same transaction (FR-020, SC-003).

The amount check (FR-007) is done by the event job before calling it: an event whose
amount or currency differs from the order total sets the event `mismatch`, alerts super
admins and pays nothing. Manual records always pay the order total.

`order.paid_at` stays "when the platform learned it" (now); the super admin's received date
goes to `payments.received_at` only, so credit validity and state changes never run in the
past.

**Rationale**: spec 034 designed `confirmPaid` as the gateway's entry point; one path keeps
activation, top-up grants and lifting consistent whoever pays.

## R4. When an order is overdue

**Decision**: a new nullable `orders.due_at`, set by `Orders::build()` when the order is a
platform order (`period`, `upgrade`, `hotel_added`, positive `adjustment`) of a subscription
in `active`, `grace` or `cancelled`: `created_at + config('billing.payment_window_days')` (7). It is null
for `first_period`, `topup`, negative adjustments and orders of a trial. A failed automatic
charge moves it to the failure time (`due_at` joins `Order::writableWhenFrozen()`).

*Overdue* = `due_at <= now`, unpaid, not voided (`Order::scopeOverdue()`). Nothing else
reads overdue, so one scope answers grace entry, lifting, the owner's list and the
super-admin list.

**Rationale**: the clarification (failed charge at once, otherwise a 7-day window). A stored
date is shown to admins (FR-016a) and indexes well.

## R5. The state machine

```text
active ──(overdue order | failed charge)──► grace ──(grace_ends_at, still overdue)──► billing_suspended
  ▲                                           │                                         │
  └──────────(no overdue left: paid/voided)───┴─────────────────────────────────────────┤
                                                                                          │
                                              expired ◄──(billing_suspension_ends_at)─────┘
```

- **Enter grace**: `grace_started_at = now`, `grace_ends_at = overdue moment + grace_days`
  (14). Only from `active`. Later overdue orders don't restart or extend it.
- **Suspend**: at `grace_ends_at` with an overdue order left → `billing_suspended`,
  `billing_suspended_at = now`, `billing_suspension_ends_at = now + suspension_days` (60).
- **Lift**: `settle()` when the subscription is `grace` or `billing_suspended` and no
  overdue order is left → `active`, clears the three dates and the notice keys. From
  `billing_suspended`, if the current period ended during the suspension, a new period starts
  now with a new anchor (`period_anchor_at = now`) and its own order (FR-019); otherwise the
  running period continues.
- **Expire**: `billing_suspended` past `billing_suspension_ends_at` → `Subscriptions::expire()`
  (the existing transition and event), with audit context `reason: billing`.
- **Extend grace**: super admin, later date only, with a reason (FR-022).

All of it lives in a new `App\Services\Billing\BillingStanding`, using
`Subscriptions::locked()` and `audit()` so each change holds the row lock and writes one
`billing.*` platform event with its trigger (FR-023). `Subscription` stays unfillable.

**Changes to spec 034 code**:

- `SubscriptionState::readOnly()` returns `[EXPIRED, BILLING_SUSPENDED]`.
- `Subscriptions::renew()` and the renewal query in `AdvanceSubscriptionsJob` run for
  `active` **and** `grace` (periods keep going in grace; they pause only in suspension).
- `PlanChanges` / `SubscriptionController::choose`: from `expired`, refused with `409`
  `reason: overdue_orders` (naming the overdue total) while the account has an unpaid,
  unvoided order with a `due_at` (FR-019a).
- `TopupController::store`: allowed in `active` and `grace` (clarification).

**Alternatives**: a separate "billing suspension" row like the manual `suspended_*` columns —
rejected: D29 wants it distinct from the manual one, and the subscription state already
exists for it and already drives read-only and AI refusal.

## R6. Scheduler

**Decision**: a new `EnforceBillingStandingJob`, every 15 minutes, `default` lane,
`withoutOverlapping()`, cross-account like `AdvanceSubscriptionsJob`. In order:

1. `active` subscriptions with an overdue order → enter grace.
2. Grace reminders (days before `grace_ends_at`, `[7, 1]`), each once, keyed in a new
   `subscriptions.billing_notices_sent` jsonb (the `trial_reminders_sent` pattern: the
   closest due reminder only).
3. `grace` past `grace_ends_at`: suspend if still overdue, else `settle()` (safety net).
4. Suspension-expiry reminder (7 days before) and expiry.

Every step is idempotent for the same moment (state filters plus notice keys). It runs
before renewal in the same 15-minute tick; order between the two jobs doesn't matter because
each re-reads state under the row lock.

## R7. Saved payment method and the one automatic charge

**Decision**: `payment_methods` table, one `active` row per account (partial unique index).
Written only from `method_saved` / `method_removed` events and from the owner's remove call
(which also asks the driver to detach it). Stores the provider's token (`encrypted` cast,
never returned), brand, last four, expiry.

When `Orders::build()` creates a platform order with a `due_at` for an account with an active
method, it dispatches `ChargeOrderJob` after commit. The job creates a `payment_attempts`
row with `trigger = automatic` — a partial unique index on `(order_id) where trigger =
'automatic'` makes "at most once" a database fact (FR-023a) — and calls `charge()`:

- `succeeded` → `confirmPaid()` with the provider reference.
- `failed` → attempt `failed`, `due_at = now`, `BillingStanding::enterGrace()` at once, and
  `PaymentFailedNotification` to the owner (mail + in-app) with the order and the checkout
  route. Never retried.
- `pending` → wait for the webhook.

Top-up orders are never charged automatically; the owner may pay one with the saved method
by choosing it explicitly (US5-4).

## R8. Who may do what

No `Permission` cases (CLAUDE.md item 4: billing is admin-only and money-bearing). Reuses
`SubscriptionPolicy`: `view` (any admin of the account) for orders, payments and the saved
method's description; `change` (owner only) for paying, saving and removing a method. Owner
write routes carry `not_impersonating` (FR-010). Pay and method routes opt out of
`subscription_active` (FR-011) and are added to `SubscriptionRouteInventoryTest`.
Super-admin routes go in `routes/superadmin.php` (guarded as a file). Hotel responses never
carry provider names, tokens, fees or payloads (FR-028): the payment resource exposes method,
reference, amount, received date and receipt link only.

## R9. Notices

- `BillingStandingNotification(kind, …)` to the owner and every admin of the account (the
  recipient query moves from `CreditAlerts::recipients()` into
  `App\Support\Billing\AccountRecipients`, shared): `grace_started`, `grace_reminder`,
  `suspended`, `expiry_reminder`, `expired`, `restored`. Mail + database, queued, after
  commit. English only (same deviation as specs 034/035).
- `PaymentFailedNotification` and `PaymentReceivedNotification` to the owner.
- Super-admin alerts (refund, dispute, mismatch, unmatched, an event that failed processing)
  go through the existing `PlatformAlerts` (mail to the platform address) and show in the
  super-admin event views. No new channel.

## R10. Refunds and disputes

Stored, linked to their payment (`payment_id` on the event), alerted to super admins. The
order stays paid and no state changes (clarification). A super admin uses an adjustment
order or a manual suspension.

## R11. Configuration

`config/billing.php` gains: `payment_window_days` (7), `grace_days` (14),
`grace_reminder_days` ([7, 1]), `billing_suspension_days` (60), `suspension_expiry_reminder_days`
(7), and `gateway` => `driver` (`none`), `return_url` (the frontend billing page),
`fake.secret`. Read through `config()` only.
