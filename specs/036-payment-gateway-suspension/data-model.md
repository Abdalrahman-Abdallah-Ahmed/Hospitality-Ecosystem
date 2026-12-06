# Data Model: Payment Gateway Contract & Billing Suspension

All tables are account-level (`hotel_group_id`), not `BelongsToHotel`, like `orders` and
`subscriptions`. UUID keys. No soft deletes on money records: they are never deleted.
Migrations: `2026_12_05_000001_add_billing_standing_to_subscriptions_and_orders.php`,
`2026_12_05_000002_create_payment_tables.php`.

## subscriptions (extended)

| Column | Type | Notes |
| --- | --- | --- |
| `grace_started_at` | timestamptz null | set on entering `grace` |
| `grace_ends_at` | timestamptz null, index | overdue moment + `grace_days`; a super admin may move it later |
| `billing_suspended_at` | timestamptz null | set on entering `billing_suspended` |
| `billing_suspension_ends_at` | timestamptz null, index | + `billing_suspension_days`; then `expired` |
| `billing_notices_sent` | jsonb null | keys like `grace_7d`, `grace_1d`, `expiry_7d`; cleared on lift |

All four dates are null outside `grace` / `billing_suspended` (cleared on lift and on expiry).

## orders (extended)

| Column | Type | Notes |
| --- | --- | --- |
| `due_at` | timestamptz null | platform orders of an `active`, `grace` or `cancelled` subscription only ([R4](research.md#r4-when-an-order-is-overdue)); moved to the failure time by a failed automatic charge |

Index `(hotel_group_id, due_at) where paid_at is null`. `due_at` joins
`Order::writableWhenFrozen()`. Scope `overdue()`: `due_at <= now`, `paid_at is null`, no
voiding adjustment.

## payments (new)

One confirmed payment of one order. Written only inside `SubscriptionPayments::confirmPaid()`.
Immutable (`Freezable`).

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid | |
| `hotel_group_id` | uuid fk | |
| `order_id` | uuid fk, **unique** | no partial payments |
| `method` | string | `PaymentMethodKind`: `gateway`, `bank_transfer`, `cash`, `cheque`, `other` |
| `provider` | string null | driver name when `gateway` |
| `reference` | string | the order's `payment_reference` |
| `amount_minor`, `currency` | bigint, char(3) | always the order total |
| `received_at` | timestamptz | the super admin's date for manual records, the event time otherwise |
| `payment_attempt_id` | uuid fk null | the attempt that produced it |
| `recorded_by` | uuid fk users null | super admin for manual records |
| `note` | text null | |
| `created_at` | timestamptz | |

## payment_attempts (new)

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid | sent to the provider as the attempt reference |
| `hotel_group_id`, `order_id` | uuid fk | |
| `provider` | string | |
| `trigger` | string | `PaymentAttemptTrigger`: `checkout`, `saved_method`, `automatic` |
| `status` | string | `PaymentAttemptStatus`: `pending` → `succeeded` / `failed` / `abandoned` |
| `provider_session_id` | string null | |
| `failure_reason` | string null | provider's reason, normalized text |
| `started_by` | uuid fk users null | the owner; null for `automatic` |
| `completed_at` | timestamptz null | |
| timestamps | | |

Unique partial index `(order_id) where trigger = 'automatic'` — the one automatic charge
(FR-023a). A `succeeded` attempt never changes status again (FR-015). Starting a checkout
marks earlier `pending` checkout attempts of the same order `abandoned`.

## payment_methods (new)

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid | |
| `hotel_group_id` | uuid fk | |
| `provider` | string | |
| `provider_token` | text, `encrypted` cast | never serialized |
| `brand`, `last_four`, `exp_month`, `exp_year` | string/smallint null | the masked description |
| `status` | string | `active` / `removed` |
| `removed_at` | timestamptz null | |
| timestamps | | |

Unique partial index `(hotel_group_id) where status = 'active'`. A new saved method replaces
(removes) the previous one in the same transaction.

## gateway_events (new)

| Column | Type | Notes |
| --- | --- | --- |
| `id` | uuid | |
| `provider` | string | |
| `provider_event_id` | string | unique with `provider` (FR-013) |
| `type` | string | `GatewayEventType` |
| `hotel_group_id` | uuid fk null | once matched |
| `order_id`, `payment_attempt_id`, `payment_id` | uuid fk null | what it matched |
| `amount_minor`, `currency` | null | as reported |
| `status` | string | `GatewayEventStatus`: `received` → `processed` / `unmatched` / `mismatch` / `ignored` / `failed` |
| `payload` | jsonb | raw provider body; super admins only |
| `error` | text null | |
| `received_at`, `processed_at` | timestamptz | |

Index `(status, received_at)` for the super-admin views.

## Enums

New: `PaymentMethodKind`, `PaymentAttemptTrigger`, `PaymentAttemptStatus`,
`GatewayEventType`, `GatewayEventStatus`, `BillingNoticeKind` (`grace_started`,
`grace_reminder`, `suspended`, `expiry_reminder`, `expired`, `restored`).
Changed: `SubscriptionState::readOnly()` adds `BILLING_SUSPENDED`; its doc comment no
longer says "entered only by SPEC-112".

## State transitions added by this spec

| From | To | Trigger | Side effects |
| --- | --- | --- | --- |
| `active` | `grace` | an order becomes overdue; a failed automatic charge | dates set; `grace_started` notice; event `billing.grace_started` with order id and trigger |
| `grace` | `grace` | super admin extends | `grace_ends_at` later; reminder keys after the new end cleared; `billing.grace_extended` with reason |
| `grace` | `billing_suspended` | `grace_ends_at` passed, still overdue | read-only; `suspended` notice; `billing.billing_suspended` |
| `grace` / `billing_suspended` | `active` | last overdue order paid or voided | dates cleared; new period if the old one ended while suspended; `restored` notice; `billing.billing_restored` with the trigger |
| `billing_suspended` | `expired` | `billing_suspension_ends_at` passed | the existing `expire()`; `expired` notice; context `reason: billing` |

Renewal keeps running in `grace`; it never runs in `billing_suspended`.
